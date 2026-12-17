<?php

namespace App\Services\LaporanBgn;

use App\Models\User;

/** Opsi penyusunan laporan: pengguna peminta dan pilihan penandatangan (Q-7). */
final class OpsiSusunLaporan
{
    /** @param array{akuntan_id?: int|null, kepala_sppg_id?: int|null} $penandatangan */
    public function __construct(
        public readonly User $pengguna,
        public readonly array $penandatangan = [],
    ) {}

    public function idAkuntan(): ?int
    {
        return $this->penandatangan['akuntan_id'] ?? null;
    }

    public function idKepalaSppg(): ?int
    {
        return $this->penandatangan['kepala_sppg_id'] ?? null;
    }
}
