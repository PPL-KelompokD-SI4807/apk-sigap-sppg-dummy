<?php

namespace App\Models\Concerns;

use App\Models\JadwalProduksi;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Relasi ke jadwal produksi induk (kolom jadwal_produksi_id), sama untuk semua model pemakainya. */
trait BagianDariJadwalProduksi
{
    public function jadwalProduksi(): BelongsTo
    {
        return $this->belongsTo(JadwalProduksi::class);
    }
}
