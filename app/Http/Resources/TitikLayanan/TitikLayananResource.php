<?php

namespace App\Http\Resources\TitikLayanan;

use App\Models\TitikLayanan;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Titik layanan. pic_telegram_chat_id tidak diekspos (hanya penanda `pic_terhubung`).
 *
 * @mixin TitikLayanan
 */
class TitikLayananResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            'id' => $this->id,
            'sppg_id' => $this->sppg_id,
            'nama' => $this->nama,
            'jenis' => $this->jenis->value,
            'alamat' => $this->alamat,
            'jarak_km' => $this->jarak_km,
            'jumlah_sasaran' => $this->jumlah_sasaran,
            'pic_nama' => $this->pic_nama,
            'pic_telepon' => $this->pic_telepon,
            'pic_terhubung' => $this->picTerhubung(),
            'is_active' => $this->is_active,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ];
    }
}
