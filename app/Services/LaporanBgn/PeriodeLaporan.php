<?php

namespace App\Services\LaporanBgn;

use Carbon\CarbonInterface;

/** Rentang tanggal laporan BGN (awal dan akhir inklusif). */
final class PeriodeLaporan
{
    public function __construct(
        public readonly CarbonInterface $awal,
        public readonly CarbonInterface $akhir,
    ) {}

    /** @return array{0: CarbonInterface, 1: CarbonInterface} */
    public function rentang(): array
    {
        return [$this->awal, $this->akhir];
    }
}
