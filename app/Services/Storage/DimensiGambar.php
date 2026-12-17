<?php

namespace App\Services\Storage;

/** Dimensi gambar siap simpan dan apakah byte-nya hasil encode ulang. */
final class DimensiGambar
{
    public readonly int $lebar;

    public readonly int $tinggi;

    public readonly bool $diencodeUlang;

    public function __construct(int $lebar, int $tinggi, bool $diencodeUlang)
    {
        $this->lebar = $lebar;
        $this->tinggi = $tinggi;
        $this->diencodeUlang = $diencodeUlang;
    }
}
