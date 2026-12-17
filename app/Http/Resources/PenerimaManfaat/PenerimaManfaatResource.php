<?php

namespace App\Http\Resources\PenerimaManfaat;

use App\Http\Resources\Concerns\KolomDasar;
use App\Models\PenerimaManfaat;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PenerimaManfaat */
class PenerimaManfaatResource extends JsonResource
{
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var PenerimaManfaat $pm */
        $pm = $this->resource;

        return [
            ...$this->identitasSppg($pm),
            'titik_layanan_id' => $pm->titik_layanan_id,
            'titik_layanan_nama' => $this->whenLoaded('titikLayanan', fn () => $pm->titikLayanan?->nama),
            'nama' => $pm->nama,
            'kelompok_sasaran' => $pm->kelompok_sasaran->value,
            'jenis_kelamin' => $pm->jenis_kelamin?->value,
            'jenjang' => $pm->jenjang?->value,
            'jenis_satuan' => $pm->jenis_satuan?->value,
            'kelas_keterangan' => $pm->kelas_keterangan,
            'catatan_alergi' => $pm->catatan_alergi,
            'is_active' => $pm->is_active,
            ...$this->capWaktu($pm),
        ];
    }
}
