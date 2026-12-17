<?php

namespace App\Services\Storage;

use App\Models\User;

/** Tujuan simpan lampiran tertunda (belum terikat record induk, lihat PengikatLampiran). */
final class TujuanLampiranTertunda
{
    public readonly int $sppgId;

    public readonly KlasifikasiLampiran $klasifikasi;

    public readonly User $pengunggah;

    public function __construct(int $sppgId, KlasifikasiLampiran $klasifikasi, User $pengunggah)
    {
        $this->sppgId = $sppgId;
        $this->klasifikasi = $klasifikasi;
        $this->pengunggah = $pengunggah;
    }

    /**
     * Atribut baris lampirans tertunda (lampiranable_type/id NULL sampai terikat).
     *
     * @return array<string, mixed>
     */
    public function atribut(GambarSiap $gambar): array
    {
        return $this->klasifikasi->atributDasar($gambar, $this->pengunggah) + [
            'sppg_id' => $this->sppgId,
            'lampiranable_type' => null,
            'lampiranable_id' => null,
        ];
    }
}
