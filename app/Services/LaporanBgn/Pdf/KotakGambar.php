<?php

namespace App\Services\LaporanBgn\Pdf;

/** Kotak penempatan gambar bukti: posisi Y serta lebar dan tinggi maksimum (mm). */
final class KotakGambar
{
    public readonly float $y;

    public readonly float $lebar;

    public readonly float $tinggi;

    public function __construct(float $y, float $lebar, float $tinggi)
    {
        $this->y = $y;
        $this->lebar = $lebar;
        $this->tinggi = $tinggi;
    }
}
