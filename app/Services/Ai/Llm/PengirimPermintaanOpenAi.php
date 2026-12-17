<?php

namespace App\Services\Ai\Llm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\Response;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Sleep;
use Throwable;

/**
 * Pengiriman satu permintaan Chat Completions: path tetap {base_url}/chat/completions, redirect tidak diikuti,
 * kunci hanya di header Authorization: Bearer. Retry maks 1 untuk koneksi/429/5xx; Retry-After dihormati hanya
 * bila <= retry_after_max_seconds dan masih dalam anggaran waktu per pesan (opsi `deadline` dari AiAgentService,
 * default time_budget_seconds). Opsi `tanpa_ulang` mematikan retry sama sekali (jalur foto).
 * Galat dilempar sebagai LlmException tanpa kunci/header/isi pesan/body mentah penyedia.
 */
final class PengirimPermintaanOpenAi
{
    /** Sisa anggaran waktu minimum (detik) agar percobaan ulang setelah galat koneksi masih layak. */
    private const MIN_RETRY_WINDOW = 5.0;

    private readonly ?string $baseUrl;

    private readonly ?string $apiKey;

    private readonly int $timeout;

    private readonly int $connectTimeout;

    private readonly int $retries;

    private readonly int $retrySleepMs;

    private readonly int $retryAfterMaxSeconds;

    private readonly int $timeBudgetSeconds;

    public function __construct(KoneksiOpenAi $koneksi, BatasWaktuPermintaanLlm $batasWaktu, KebijakanUlangLlm $kebijakanUlang)
    {
        $this->baseUrl = $koneksi->baseUrl;
        $this->apiKey = $koneksi->apiKey;
        $this->timeout = $batasWaktu->timeout;
        $this->connectTimeout = $batasWaktu->connectTimeout;
        $this->timeBudgetSeconds = $batasWaktu->timeBudgetSeconds;
        $this->retries = $kebijakanUlang->retries;
        $this->retrySleepMs = $kebijakanUlang->retrySleepMs;
        $this->retryAfterMaxSeconds = $kebijakanUlang->retryAfterMaxSeconds;
    }

    /**
     * @param  array<string, mixed>  $body
     * @param  array<string, mixed>  $options
     */
    public function kirim(array $body, array $options): Response
    {
        $deadline = isset($options['deadline']) && is_numeric($options['deadline'])
            ? (float) $options['deadline']
            : microtime(true) + $this->timeBudgetSeconds;
        $perCall = max(1, min($this->timeout, (int) ($options['timeout'] ?? $this->timeout)));
        // tanpa_ulang (jalur foto): satu percobaan saja, termasuk untuk 429 dengan Retry-After pendek.
        $attempts = ($options['tanpa_ulang'] ?? false) === true ? 1 : 1 + max(0, min(1, $this->retries));
        $konteks = new KonteksPengirimanLlm(rtrim((string) $this->baseUrl, '/').OpenAiCompatibleLlmClient::PATH, $body, $perCall, $deadline);

        for ($attempt = 1; ; $attempt++) {
            $response = $this->cobaKirim($konteks, $attempt < $attempts);

            if ($response === null) {
                continue; // galat koneksi yang masih boleh diulang; jeda sudah dilakukan
            }

            if ($response->successful()) {
                return $response;
            }

            if ($this->tungguUlang($response, $attempt < $attempts, $deadline)) {
                continue;
            }

            // Body galat penyedia hanya diringkas (kode/tipe/path; bisa memuat potongan prompt -> tidak disimpan mentah).
            throw LlmException::fromProvider(
                $response->status(),
                $response->status() === 429 ? self::retryAfterSeconds($response) : null,
                RingkasanGalatOpenAi::info($response, is_array($body['tools'] ?? null) ? $body['tools'] : []),
            );
        }
    }

    /** Satu percobaan HTTP. Null = galat koneksi yang diulang (setelah jeda); selain itu respons penyedia. */
    private function cobaKirim(KonteksPengirimanLlm $konteks, bool $bolehUlang): ?Response
    {
        $remaining = $konteks->deadline - microtime(true);

        if ($remaining < 1) {
            throw LlmException::timeout();
        }

        $timeout = max(1, min($konteks->perCall, (int) floor($remaining)));

        try {
            return Http::withToken((string) $this->apiKey)
                ->acceptJson()
                ->asJson()
                ->withoutRedirecting()
                ->timeout($timeout)
                ->connectTimeout(min($this->connectTimeout, $timeout))
                ->post($konteks->url, $konteks->body);
        } catch (ConnectionException) {
            if ($bolehUlang && $konteks->deadline - microtime(true) >= self::MIN_RETRY_WINDOW) {
                Sleep::for($this->retrySleepMs)->milliseconds();

                return null;
            }

            throw LlmException::timeout();
        } catch (Throwable $e) {
            // Pesan exception asli tidak diteruskan (bisa memuat URL/header).
            throw new LlmException(new IntiGalatLlm('Permintaan ke layanan LLM gagal ('.class_basename($e).').', LlmException::TIDAK_TERSEDIA, null, 'klien'));
        }
    }

    /** True bila respons 429/5xx diulang setelah jeda yang masih muat dalam anggaran waktu. */
    private function tungguUlang(Response $response, bool $bolehUlang, float $deadline): bool
    {
        $status = $response->status();

        if (! $bolehUlang || ($status !== 429 && $status < 500)) {
            return false;
        }

        $retryAfter = $status === 429 ? self::retryAfterSeconds($response) : null;
        $wait = $retryAfter ?? $this->retrySleepMs / 1000;

        if ($wait > $this->retryAfterMaxSeconds || microtime(true) + $wait + 1 >= $deadline) {
            return false;
        }

        Sleep::for((int) ceil($wait * 1000))->milliseconds();

        return true;
    }

    /** Detik dari header Retry-After (angka atau tanggal HTTP); null bila tidak ada/tidak sah. */
    private static function retryAfterSeconds(Response $response): ?float
    {
        $value = trim($response->header('Retry-After'));

        if ($value === '') {
            return null;
        }

        if (is_numeric($value)) {
            return max(0.0, (float) $value);
        }

        $at = strtotime($value);

        return $at === false ? null : (float) max(0, $at - time());
    }
}
