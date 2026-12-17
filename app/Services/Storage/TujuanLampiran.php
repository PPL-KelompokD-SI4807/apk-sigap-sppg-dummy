<?php

namespace App\Services\Storage;

use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Tujuan simpan lampiran terikat record induk. */
final class TujuanLampiran
{
    public readonly Model $pemilik;

    public readonly KlasifikasiLampiran $klasifikasi;

    public readonly ?User $pengunggah;

    public function __construct(Model $pemilik, KlasifikasiLampiran $klasifikasi, ?User $pengunggah)
    {
        $this->pemilik = $pemilik;
        $this->klasifikasi = $klasifikasi;
        $this->pengunggah = $pengunggah;
    }

    /**
     * Atribut baris lampirans untuk tujuan ini.
     *
     * @return array<string, mixed>
     */
    public function atribut(GambarSiap $gambar, int $sppgId): array
    {
        return $this->klasifikasi->atributDasar($gambar, $this->pengunggah) + [
            'sppg_id' => $sppgId,
            'lampiranable_type' => $this->pemilik->getMorphClass(),
            'lampiranable_id' => $this->pemilik->getKey(),
        ];
    }
}
