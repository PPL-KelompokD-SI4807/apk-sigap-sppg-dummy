<?php

namespace App\Services\LaporanBgn\Pdf;

/** Tata letak baris label-nilai: indentasi dan lebar kolom label (mm). */
final class TataKv
{
    public function __construct(
        public readonly float $indent = 0,
        public readonly float $lebarLabel = 30,
    ) {}
}
