<?php

namespace App\Support;

/**
 * Validasi URL endpoint layanan eksternal (LLM, STT) yang HANYA berasal dari config (mitigasi SSRF):
 * wajib https, host ada, tanpa userinfo, tanpa query, tanpa fragmen, tanpa spasi/karakter kontrol.
 * Pengalihan (redirect) dimatikan di sisi klien HTTP masing-masing.
 */
final class HttpsEndpoint
{
    public static function valid(mixed $url): bool
    {
        if (! self::bentukDasarValid($url)) {
            return false;
        }

        $parts = parse_url($url);

        return is_array($parts) && self::komponenValid($url, $parts);
    }

    /** String non-kosong, panjang wajar, tanpa spasi/karakter kontrol/backslash. */
    private static function bentukDasarValid(mixed $url): bool
    {
        return is_string($url) && $url !== '' && strlen($url) <= 2048
            && preg_match('/[\s\x00-\x1F\x7F\\\\]/', $url) !== 1;
    }

    /** Skema https, host ada, tanpa userinfo/query/fragmen. */
    private static function komponenValid(string $url, array $parts): bool
    {
        if (strtolower((string) ($parts['scheme'] ?? '')) !== 'https' || ($parts['host'] ?? '') === '') {
            return false;
        }

        foreach (['user', 'pass', 'query', 'fragment'] as $komponen) {
            if (isset($parts[$komponen])) {
                return false;
            }
        }

        return strpbrk($url, '@?#') === false;
    }
}
