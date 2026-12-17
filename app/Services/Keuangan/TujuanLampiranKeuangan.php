<?php

namespace App\Services\Keuangan;

use App\Models\User;
use App\Services\Storage\KlasifikasiLampiran;

/** Tujuan lampiran keuangan: klasifikasi, kolom path pada model, dan pengunggah. */
final class TujuanLampiranKeuangan
{
    public readonly KlasifikasiLampiran $klasifikasi;

    public readonly string $kolom;

    public readonly User $pengunggah;

    public function __construct(KlasifikasiLampiran $klasifikasi, string $kolom, User $pengunggah)
    {
        $this->klasifikasi = $klasifikasi;
        $this->kolom = $kolom;
        $this->pengunggah = $pengunggah;
    }
}
