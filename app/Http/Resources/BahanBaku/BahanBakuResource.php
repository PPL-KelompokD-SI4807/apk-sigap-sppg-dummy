<?php

namespace App\Http\Resources\BahanBaku;

use App\Http\Resources\Concerns\KolomDasar;
use App\Models\BahanBaku;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin BahanBaku */
class BahanBakuResource extends JsonResource
{
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var BahanBaku $b */
        $b = $this->resource;

        return [
            ...$this->identitasSppg($b),
            'pemasok_id' => $b->pemasok_id,
            'pemasok' => $this->whenLoaded('pemasok', fn () => $this->referensiNama($b->pemasok)),
            'kode' => $b->kode,
            'nama' => $b->nama,
            'kategori' => $b->kategori?->value,
            'kategori_label' => $b->kategori?->label(),
            'satuan' => $b->satuan,
            'stok' => (float) $b->stok,
            'stok_minimum' => (float) $b->stok_minimum,
            'kedaluwarsa_terdekat' => $b->kedaluwarsa_terdekat?->toDateString(),
            'stok_menipis' => $b->isStokMenipis(),
            'akan_kedaluwarsa' => $b->isAkanKedaluwarsa((int) config('gudang.kedaluwarsa_hari', 3)),
            ...$this->capWaktu($b),
        ];
    }
}
