<?php

namespace App\Http\Resources\TitikLayanan;

use App\Http\Resources\Concerns\KolomDasar;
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
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var TitikLayanan $titik */
        $titik = $this->resource;

        return [
            ...$this->identitasSppg($titik),
            'nama' => $titik->nama,
            'jenis' => $titik->jenis->value,
            'alamat' => $titik->alamat,
            'jarak_km' => $titik->jarak_km,
            'jumlah_sasaran' => $titik->jumlah_sasaran,
            'pic_nama' => $titik->pic_nama,
            'pic_telepon' => $titik->pic_telepon,
            'pic_terhubung' => $titik->picTerhubung(),
            'is_active' => $titik->is_active,
            ...$this->capWaktu($titik),
        ];
    }
}
