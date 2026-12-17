<?php

namespace App\Services\Keuangan;

/** Konversi nilai nominal DB menjadi rupiah bulat tanpa aritmetika float berantai. */
final class Rupiah
{
    /** Rupiah bulat dari nilai DB (string desimal, int, atau float) tanpa aritmetika float berantai. */
    public static function bulat(mixed $nilai): int
    {
        if ($nilai === null || $nilai === '') {
            return 0;
        }

        if (is_int($nilai)) {
            return $nilai;
        }

        if (is_float($nilai)) {
            return (int) round($nilai);
        }

        $teks = trim((string) $nilai);
        $negatif = str_starts_with($teks, '-');
        [$bulat, $pecahan] = array_pad(explode('.', ltrim($teks, '-+'), 2), 2, '');
        $hasil = (int) ($bulat === '' ? '0' : $bulat);

        if ($pecahan !== '' && (int) $pecahan[0] >= 5) {
            $hasil++;
        }

        return $negatif ? -$hasil : $hasil;
    }
}
