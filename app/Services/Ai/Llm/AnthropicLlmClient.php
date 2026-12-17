<?php

namespace App\Services\Ai\Llm;

use Illuminate\Http\Client\ConnectionException;
use Illuminate\Http\Client\RequestException;
use Illuminate\Support\Facades\Http;
use Throwable;

/**
 * LlmClient untuk Anthropic Messages API (function calling = blok tool_use/tool_result,
 * gambar = blok image base64). Pemetaan pesan di PemetaPesanAnthropic, penguraian respons
 * di PenguraiResponsAnthropic; kelas ini memegang konfigurasi dan pengiriman HTTP.
 *
 * Keamanan: kunci API hanya dari config('ai.anthropic.api_key') (env LLM_API_KEY) dan hanya
 * dikirim di header x-api-key. Exception dibungkus LlmException tanpa kunci, tanpa isi pesan,
 * dan tanpa body respons mentah. Timeout dan retry terbatas (hanya galat koneksi/429/5xx).
 */
class AnthropicLlmClient implements LlmClient
{
    private readonly ?string $apiKey;

    private readonly string $model;

    private readonly string $baseUrl;

    private readonly string $version;

    private readonly int $timeout;

    private readonly int $connectTimeout;

    private readonly int $retries;

    private readonly int $retrySleepMs;

    public function __construct(
        KoneksiAnthropic $koneksi,
        BatasWaktuPermintaanLlm $batasWaktu = new BatasWaktuPermintaanLlm,
        KebijakanUlangLlm $kebijakanUlang = new KebijakanUlangLlm,
        private readonly int $maxTokens = 1024,
    ) {
        $this->apiKey = $koneksi->apiKey;
        $this->model = $koneksi->model;
        $this->baseUrl = $koneksi->baseUrl;
        $this->version = $koneksi->version;
        $this->timeout = $batasWaktu->timeout;
        $this->connectTimeout = $batasWaktu->connectTimeout;
        $this->retries = $kebijakanUlang->retries;
        $this->retrySleepMs = $kebijakanUlang->retrySleepMs;
    }

    public static function fromConfig(): self
    {
        $c = (array) config('ai.anthropic');

        return new self(
            KoneksiAnthropic::dariConfig($c),
            new BatasWaktuPermintaanLlm(
                timeout: (int) ($c['timeout'] ?? 20),
                connectTimeout: (int) ($c['connect_timeout'] ?? 5),
            ),
            new KebijakanUlangLlm(
                retries: (int) ($c['retries'] ?? 1),
                retrySleepMs: (int) ($c['retry_sleep_ms'] ?? 500),
            ),
            maxTokens: (int) ($c['max_tokens'] ?? 1024),
        );
    }

    public function modelName(): string
    {
        return $this->model;
    }

    public function chat(array $messages, array $tools, array $options = []): LlmResponse
    {
        if ($this->apiKey === null || $this->apiKey === '') {
            throw LlmException::notConfigured();
        }

        $body = array_filter([
            'model' => $this->model,
            'max_tokens' => (int) ($options['max_tokens'] ?? $this->maxTokens),
            'system' => isset($options['system']) ? (string) $options['system'] : null,
            'messages' => PemetaPesanAnthropic::pesan($messages),
            'tools' => $tools === [] ? null : array_map(fn (array $t) => [
                'name' => $t['name'],
                'description' => $t['description'],
                'input_schema' => $t['input_schema'],
            ], $tools),
        ], fn ($v) => $v !== null);

        try {
            $response = Http::baseUrl(rtrim($this->baseUrl, '/'))
                ->withHeaders(['x-api-key' => $this->apiKey, 'anthropic-version' => $this->version])
                ->acceptJson()
                ->asJson()
                ->timeout((int) ($options['timeout'] ?? $this->timeout))
                ->connectTimeout($this->connectTimeout)
                ->retry(
                    // tanpa_ulang (pesan foto): gambar dikirim langsung ke model ini; ulang 429 = kuota habis.
                    ($options['tanpa_ulang'] ?? false) === true ? 1 : $this->retries + 1,
                    $this->retrySleepMs,
                    fn (Throwable $e) => $e instanceof ConnectionException
                        || ($e instanceof RequestException && ($e->response->status() === 429 || $e->response->serverError())),
                    throw: false,
                )
                ->post('/v1/messages', $body);
        } catch (ConnectionException) {
            throw LlmException::timeout();
        } catch (Throwable $e) {
            throw new LlmException(new IntiGalatLlm('Permintaan ke layanan LLM gagal ('.class_basename($e).').'));
        }

        return PenguraiResponsAnthropic::urai($response, $this->model);
    }

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public function convertMessages(array $messages): array
    {
        return PemetaPesanAnthropic::pesan($messages);
    }
}
