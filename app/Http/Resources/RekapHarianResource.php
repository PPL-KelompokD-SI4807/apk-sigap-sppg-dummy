<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsWib;
use App\Http\Resources\Concerns\KolomDasar;
use App\Models\RekapHarian;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin RekapHarian */
class RekapHarianResource extends JsonResource
{
    use FormatsWib, KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        return [
            ...$this->identitasSppg($this->resource),
            'tanggal' => $this->tanggal->toDateString(),
            'ringkasan' => $this->ringkasan,
            'catatan' => $this->catatan,
            'status_kirim' => $this->status_kirim->value,
            'dikirim_pada' => $this->wib($this->dikirim_pada),
            'disusun_oleh' => $this->referensiPengguna($this->penyusun),
            'disusun_pada' => $this->wib($this->disusun_pada),
            ...$this->capWaktuWib($this->resource),
        ];
    }
}
