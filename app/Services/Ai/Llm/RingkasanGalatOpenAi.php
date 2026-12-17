<?php

namespace App\Services\Ai\Llm;

use Illuminate\Http\Client\Response;

/**
 * Ringkasan galat penyedia yang AMAN untuk log dan catatan perbaikan ke model: hanya `error.code` dan `error.type`
 * (pola ketat), dan khusus `tool_use_failed`: nama tool (hanya bila termasuk tool yang DIKIRIM), JSON pointer
 * argumen yang ditolak, dan kode masalah dari kosakata tetap. `error.message` mentah dan `failed_generation`
 * TIDAK pernah disimpan, di-log, atau dikirim balik (lihat GalatPemanggilanTool untuk turunannya).
 */
final class RingkasanGalatOpenAi
{
    /** Batas body galat penyedia (byte) yang masih diringkas; lebih besar = tidak dibaca. */
    private const MAX_ERROR_BODY = 32768;

    /**
     * @param  list<array<string, mixed>>  $tools  tool format Chat Completions pada permintaan yang gagal
     * @return array{kode?: string, tipe?: string, tool?: string, masalah?: list<string>, jalur?: list<string>, argumen?: array<string, mixed>, batas?: string, coba_lagi?: float}
     */
    public static function info(Response $response, array $tools = []): array
    {
        $error = self::galatDariBody($response);

        if ($error === null) {
            return [];
        }

        $info = array_filter([
            'kode' => self::kodeAman($error['code'] ?? null),
            'tipe' => self::kodeAman($error['type'] ?? null),
        ]);

        $info = self::tambahBatasLaju($info, $response->status(), $error);

        if (($info['kode'] ?? null) !== LlmException::KODE_TOOL_GAGAL || ! is_string($error['message'] ?? null)) {
            return $info;
        }

        return $info + GalatPemanggilanTool::ringkas($error, $tools);
    }

    /** @return array<string, mixed>|null */
    private static function galatDariBody(Response $response): ?array
    {
        $raw = $response->body();

        if ($raw === '' || strlen($raw) > self::MAX_ERROR_BODY) {
            return null;
        }

        $json = json_decode($raw, true, 16);
        $error = is_array($json) ? ($json['error'] ?? null) : null;

        return is_array($error) ? $error : null;
    }

    /**
     * 429/413 batas laju: hanya JENIS batas (kosakata tetap) dan angka "try again in" yang diambil dari pesan;
     * pesan mentah tidak disimpan.
     *
     * @param  array<string, mixed>  $info
     * @param  array<string, mixed>  $error
     * @return array<string, mixed>
     */
    private static function tambahBatasLaju(array $info, int $status, array $error): array
    {
        if (! in_array($status, [413, 429], true) || ! is_string($error['message'] ?? null)) {
            return $info;
        }

        $pesan = substr($error['message'], 0, 1000);
        $batas = self::jenisBatas($pesan);
        $detik = self::detikCobaLagi($pesan);

        if ($batas !== null) {
            $info['batas'] = $batas;
        }

        if ($detik !== null) {
            $info['coba_lagi'] = $detik;
        }

        return $info;
    }

    /**
     * Durasi "try again in <durasi>" -> detik. Durasi = deret angka+satuan h/m/s/ms (mis. 1h2m, 2m3s, 1.5s, 500ms).
     * Bentuk lain (tanpa satuan, satuan tak dikenal) = null (tidak dianggap andal).
     */
    public static function detikCobaLagi(string $pesan): ?float
    {
        if (preg_match('/try again in ((?:\d{1,6}(?:\.\d{1,6})?(?:ms|h|m|s))+)(?![a-z])/i', $pesan, $m) !== 1) {
            return null;
        }

        preg_match_all('/(\d{1,6}(?:\.\d{1,6})?)(ms|h|m|s)/i', $m[1], $bagian, PREG_SET_ORDER);
        $detik = 0.0;

        foreach ($bagian as [, $angka, $satuan]) {
            $detik += (float) $angka * match (strtolower($satuan)) {
                'h' => 3600,
                'm' => 60,
                'ms' => 0.001,
                default => 1,
            };
        }

        return $detik;
    }

    /** Jenis batas laju dari pesan galat penyedia (pola Groq/OpenAI: "tokens per minute (TPM)", dst.). */
    private static function jenisBatas(string $pesan): ?string
    {
        return match (true) {
            preg_match('/tokens per day|\(TPD\)/i', $pesan) === 1 => LlmException::BATAS_TPD,
            preg_match('/requests per day|\(RPD\)/i', $pesan) === 1 => LlmException::BATAS_RPD,
            preg_match('/tokens per minute|\(TPM\)/i', $pesan) === 1 => LlmException::BATAS_TPM,
            preg_match('/requests per minute|\(RPM\)/i', $pesan) === 1 => LlmException::BATAS_RPM,
            default => null,
        };
    }

    private static function kodeAman(mixed $nilai): ?string
    {
        return is_string($nilai) && preg_match('/^[A-Za-z0-9_.-]{1,64}$/', $nilai) === 1 ? strtolower($nilai) : null;
    }
}
