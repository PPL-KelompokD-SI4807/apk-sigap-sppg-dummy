<?php

namespace App\Services\Keuangan;

use App\Models\User;

/** Pencatat + SPPG tujuan pencatatan keuangan. */
final class KonteksPencatatanKeuangan
{
    public function __construct(
        public readonly User $pengguna,
        public readonly int $sppgId,
    ) {}
}
