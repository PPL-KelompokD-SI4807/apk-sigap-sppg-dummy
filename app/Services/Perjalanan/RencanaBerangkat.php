<?php

namespace App\Services\Perjalanan;

use App\Models\TitikLayanan;
use Carbon\Carbon;

/** Rencana keberangkatan terhitung: titik tujuan, waktu berangkat, dan estimasi tiba. */
final class RencanaBerangkat
{
    public readonly TitikLayanan $titik;

    public readonly Carbon $berangkat;

    public readonly EstimasiTiba $estimasi;

    public function __construct(TitikLayanan $titik, Carbon $berangkat, EstimasiTiba $estimasi)
    {
        $this->titik = $titik;
        $this->berangkat = $berangkat;
        $this->estimasi = $estimasi;
    }

    public function titikId(): int
    {
        return (int) $this->titik->id;
    }

    public function jamBerangkat(): string
    {
        return $this->berangkat->format('H:i');
    }

    public function jamTiba(): string
    {
        return $this->estimasi->tiba->format('H:i');
    }

    /** @return array<string, mixed> kolom waktu notifikasi perjalanan dari rencana ini */
    public function isiWaktu(): array
    {
        return [
            'waktu_berangkat' => $this->berangkat,
            'estimasi_tiba' => $this->estimasi->tiba,
            'estimasi_menit' => $this->estimasi->menit,
            'estimasi_sumber' => $this->estimasi->sumber,
        ];
    }
}
