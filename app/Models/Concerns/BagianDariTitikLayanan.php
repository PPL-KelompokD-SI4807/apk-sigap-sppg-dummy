<?php

namespace App\Models\Concerns;

use App\Models\TitikLayanan;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

/** Relasi ke titik layanan induk (kolom titik_layanan_id), sama untuk semua model pemakainya. */
trait BagianDariTitikLayanan
{
    public function titikLayanan(): BelongsTo
    {
        return $this->belongsTo(TitikLayanan::class);
    }
}
