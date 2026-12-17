<?php

namespace App\Services\Ai\Tools;

/**
 * Pemeriksaan nilai skalar argumen tool (teks dan angka) terhadap skemanya, bagian dari
 * ArgumentValidator. Mengembalikan daftar pesan galat; kosong berarti sah.
 */
final class PemeriksaSkalarArgumen
{
    /** Format (Cf: zero-width, bidi, BOM, tag), pemisah baris/paragraf Unicode, dan huruf "kosong" Hangul. */
    private const INVISIBLE = '/[\p{Cf}\x{2028}\x{2029}\x{115F}\x{1160}\x{3164}\x{FFA0}]/u';

    /**
     * Tipe skema yang cocok dengan nilai, dari daftar tipe yang diizinkan; null bila tidak ada.
     *
     * @param  list<string>  $types
     */
    public static function cocokTipe(array $types, mixed $value): ?string
    {
        foreach ($types as $type) {
            if (self::cocokSatu($type, $value)) {
                return $type;
            }
        }

        return null;
    }

    private static function cocokSatu(string $type, mixed $value): bool
    {
        return match ($type) {
            'object' => is_array($value) && ($value === [] || ! array_is_list($value)),
            'array' => is_array($value) && array_is_list($value),
            'string' => is_string($value),
            'integer' => is_int($value) || (is_float($value) && floor($value) === $value && abs($value) < PHP_INT_MAX),
            'number' => is_int($value) || (is_float($value) && is_finite($value)),
            'boolean' => is_bool($value),
            default => false,
        };
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    public static function periksaString(array $schema, string $value, string $label): array
    {
        $length = mb_strlen($value);
        $max = (int) ($schema['maxLength'] ?? ArgumentValidator::DEFAULT_MAX_STRING);
        $min = (int) ($schema['minLength'] ?? 0);

        if (self::karakterTidakValid($value)) {
            return ["{$label}: memuat karakter tidak valid."];
        }

        if ($length > $max || $length < $min) {
            return ["{$label}: panjang harus {$min}-{$max} karakter."];
        }

        if (isset($schema['pattern']) && @preg_match('#'.str_replace('#', '\#', (string) $schema['pattern']).'#u', $value) !== 1) {
            return ["{$label}: format tidak sesuai."];
        }

        return self::cekFormat($schema, $value, $label);
    }

    /**
     * Karakter NUL/kontrol (selain tab/baris baru) dan karakter Unicode tak terlihat yang dapat
     * menyembunyikan instruksi di payload draf.
     */
    private static function karakterTidakValid(string $value): bool
    {
        return ! mb_check_encoding($value, 'UTF-8')
            || preg_match('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/', $value) === 1
            || preg_match(self::INVISIBLE, $value) === 1;
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    private static function cekFormat(array $schema, string $value, string $label): array
    {
        $format = $schema['format'] ?? null;

        if ($format === 'date') {
            $d = \DateTimeImmutable::createFromFormat('!Y-m-d', $value);

            return $d === false || $d->format('Y-m-d') !== $value
                ? ["{$label}: tanggal harus YYYY-MM-DD."]
                : [];
        }

        return $format === 'time' && preg_match('/^([01]\d|2[0-3]):[0-5]\d$/', $value) !== 1
            ? ["{$label}: jam harus HH:MM."]
            : [];
    }

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string>
     */
    public static function periksaAngka(array $schema, int|float $value, string $label): array
    {
        $galat = [];

        if (isset($schema['minimum']) && $value < $schema['minimum']) {
            $galat[] = "{$label}: minimal {$schema['minimum']}.";
        }

        if (isset($schema['maximum']) && $value > $schema['maximum']) {
            $galat[] = "{$label}: maksimal {$schema['maximum']}.";
        }

        return $galat;
    }
}
