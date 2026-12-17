<?php

namespace App\Services\Perjalanan;

use Carbon\CarbonInterface;

/** Masukan hitung estimasi tiba: waktu berangkat + estimasi manual opsional (menit). */
final class MasukanEstimasi
{
    public function __construct(
        public readonly CarbonInterface $berangkat,
        public readonly ?int $manualMenit = null,
    ) {}
}
