<?php

namespace App\Services\Dashboard\Widget;

use App\Services\Keuangan\Rupiah;

/** Pembantu kecil bersama kelas widget. */
trait Format
{
    /**
     * Setiap widget memuat `periode` (hari ini / bulan berjalan / tren / saat ini) di kunci pertama.
     *
     * @param  array<string, mixed>  $periode
     * @param  array<string, mixed>  $isi
     * @return array<string, mixed>
     */
    protected function widget(array $periode, array $isi): array
    {
        return ['periode' => $periode] + $isi;
    }

    protected function persen(int|float $bagian, int|float $total): ?float
    {
        return $total > 0 ? round($bagian * 100 / $total, 2) : null;
    }

    /** Rupiah bulat dari nilai DB (string desimal, int, atau float) tanpa aritmetika float berantai. */
    protected function rupiah(mixed $nilai): int
    {
        return Rupiah::bulat($nilai);
    }

    /** Kunci hari Y-m-d dari nilai DATE/DATETIME mentah. */
    protected function hari(mixed $nilai): string
    {
        return substr((string) $nilai, 0, 10);
    }
}
