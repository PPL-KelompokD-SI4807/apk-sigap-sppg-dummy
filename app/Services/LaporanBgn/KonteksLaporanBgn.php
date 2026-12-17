<?php

namespace App\Services\LaporanBgn;

use App\Models\Sppg;
use Carbon\CarbonImmutable;

/** Konteks penyusunan satu lampiran: SPPG, periode, dan penyamaran investor. */
final class KonteksLaporanBgn
{
    public readonly Sppg $sppg;

    public readonly PeriodeLaporan $periode;

    public readonly bool $samarkan;

    public function __construct(Sppg $sppg, PeriodeLaporan $periode, bool $samarkan)
    {
        $this->sppg = $sppg;
        $this->periode = $periode;
        $this->samarkan = $samarkan;
    }

    public function sppgId(): int
    {
        return (int) $this->sppg->getKey();
    }

    public function awal(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->periode->awal);
    }

    public function akhir(): CarbonImmutable
    {
        return CarbonImmutable::instance($this->periode->akhir);
    }
}
