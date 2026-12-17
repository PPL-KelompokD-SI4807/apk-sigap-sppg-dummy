<?php

namespace App\Http\Resources\Armada;

use App\Http\Resources\Concerns\KolomDasar;
use App\Models\Armada;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Armada */
class ArmadaResource extends JsonResource
{
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Armada $armada */
        $armada = $this->resource;

        return [
            ...$this->identitasSppg($armada),
            'plat_nomor' => $armada->plat_nomor,
            'jenis' => $armada->jenis,
            'kapasitas_box' => $armada->kapasitas_box,
            'status' => $armada->status->value,
            ...$this->capWaktu($armada),
        ];
    }
}
