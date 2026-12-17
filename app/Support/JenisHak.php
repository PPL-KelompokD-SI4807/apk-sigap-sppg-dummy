<?php

namespace App\Support;

/** Huruf hak + sub-jenis data untuk pemeriksaan RBAC per jenis. */
final class JenisHak
{
    public readonly string $letter;

    public readonly string $jenis;

    public function __construct(string $letter, string $jenis)
    {
        $this->letter = $letter;
        $this->jenis = $jenis;
    }
}
