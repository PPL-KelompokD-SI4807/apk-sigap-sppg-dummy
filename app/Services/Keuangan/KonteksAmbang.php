<?php

namespace App\Services\Keuangan;

/** Konteks evaluasi ambang anggaran satu SPPG + periode. */
final class KonteksAmbang
{
    public readonly int $sppgId;

    public readonly string $periode;

    public readonly bool $persenjataiUlang;

    public function __construct(int $sppgId, string $periode, bool $persenjataiUlang)
    {
        $this->sppgId = $sppgId;
        $this->periode = $periode;
        $this->persenjataiUlang = $persenjataiUlang;
    }
}
