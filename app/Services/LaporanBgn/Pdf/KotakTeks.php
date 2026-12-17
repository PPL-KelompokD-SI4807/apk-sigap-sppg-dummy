<?php

namespace App\Services\LaporanBgn\Pdf;

/** Kotak teks tanda tangan: posisi X/Y dan lebar kolom (mm). */
final class KotakTeks
{
    public readonly float $x;

    public readonly float $y;

    public readonly float $lebar;

    public function __construct(float $x, float $y, float $lebar)
    {
        $this->x = $x;
        $this->y = $y;
        $this->lebar = $lebar;
    }
}
