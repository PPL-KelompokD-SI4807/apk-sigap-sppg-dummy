<?php

namespace App\Http\Resources\MenuGizi;

use App\Http\Resources\Concerns\KolomDasar;
use App\Models\StandarGizi;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin StandarGizi */
class StandarGiziResource extends JsonResource
{
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var StandarGizi $s */
        $s = $this->resource;
        $data = [
            ...$this->identitasSppg($s),
            'kelompok_sasaran' => $s->kelompok_sasaran?->value,
        ];

        foreach (['energi', 'protein', 'lemak', 'karbohidrat', 'serat'] as $zat) {
            $data["{$zat}_min"] = (float) $s->{"{$zat}_min"};
            $data["{$zat}_max"] = (float) $s->{"{$zat}_max"};
        }

        $data['updated_at'] = $s->updated_at?->toIso8601String();

        return $data;
    }
}
