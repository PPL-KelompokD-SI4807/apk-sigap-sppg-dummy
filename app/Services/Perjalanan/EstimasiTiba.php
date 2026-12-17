<?php

namespace App\Services\Perjalanan;

use Carbon\Carbon;

/** Hasil estimasi tiba: durasi menit, waktu tiba, dan sumber perhitungan. */
final class EstimasiTiba
{
    public const SUMBER_MANUAL = 'manual';

    public const SUMBER_JARAK = 'jarak';

    public const SUMBER_JADWAL = 'jadwal';

    public const SUMBER_DEFAULT = 'default';

    public readonly int $menit;

    public readonly Carbon $tiba;

    public readonly string $sumber;

    public function __construct(int $menit, Carbon $tiba, string $sumber)
    {
        $this->menit = $menit;
        $this->tiba = $tiba;
        $this->sumber = $sumber;
    }

    /** @return array{menit: int, tiba: Carbon, sumber: string} */
    public function keArray(): array
    {
        return ['menit' => $this->menit, 'tiba' => $this->tiba, 'sumber' => $this->sumber];
    }
}
