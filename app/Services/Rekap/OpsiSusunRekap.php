<?php

namespace App\Services\Rekap;

use App\Models\User;

/** Opsi penyusunan snapshot rekap: penyusun + catatan (setCatatan: timpa catatan lama). */
final class OpsiSusunRekap
{
    public readonly ?User $oleh;

    public readonly ?string $catatan;

    public readonly bool $setCatatan;

    public function __construct(?User $oleh = null, ?string $catatan = null, bool $setCatatan = false)
    {
        $this->oleh = $oleh;
        $this->catatan = $catatan;
        $this->setCatatan = $setCatatan;
    }
}
