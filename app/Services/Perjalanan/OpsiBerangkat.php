<?php

namespace App\Services\Perjalanan;

use App\Models\NotifikasiPerjalanan;
use Carbon\CarbonInterface;
use Closure;

/** Opsi keberangkatan: waktu berangkat, estimasi manual, dan hook setelah simpan (audit Bot). */
final class OpsiBerangkat
{
    public readonly ?CarbonInterface $berangkat;

    public readonly ?int $manualMenit;

    /** @var (Closure(NotifikasiPerjalanan): void)|null */
    public readonly ?Closure $setelahSimpan;

    /** @param (Closure(NotifikasiPerjalanan): void)|null $setelahSimpan dijalankan setelah baris disimpan dan SEBELUM event dipancarkan, di transaksi yang sama */
    public function __construct(?CarbonInterface $berangkat = null, ?int $manualMenit = null, ?Closure $setelahSimpan = null)
    {
        $this->berangkat = $berangkat;
        $this->manualMenit = $manualMenit;
        $this->setelahSimpan = $setelahSimpan;
    }
}
