<?php

namespace App\Http\Resources\Keuangan;

use App\Http\Resources\Concerns\FormatsWib;
use App\Http\Resources\Concerns\KolomDasar;
use App\Http\Resources\LampiranResource;
use App\Models\PencairanDana;
use App\Services\Keuangan\BudgetService;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin PencairanDana */
class PencairanDanaResource extends JsonResource
{
    use FormatsWib, KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var PencairanDana $p */
        $p = $this->resource;
        $bukti = $p->lampiranUntukPath($p->bukti_path);

        return [
            ...$this->identitasSppg($p),
            'periode' => $p->periode,
            'sumber_dana' => $p->sumber_dana,
            'nominal' => app(BudgetService::class)->rupiah($p->getRawOriginal('nominal') ?? $p->nominal),
            'tanggal_cair' => $p->tanggal_cair?->toDateString(),
            'no_referensi' => $p->no_referensi,
            'catatan' => $p->catatan,
            'bukti' => $bukti === null ? null : ['lampiran_id' => $bukti->id, 'url' => $bukti->url(), 'mime' => $bukti->mime, 'ukuran' => $bukti->ukuran],
            'lampiran' => LampiranResource::collection($p->relationLoaded('lampirans') ? $p->lampirans : $p->lampirans()->get()),
            'dicatat_oleh' => $this->referensiPengguna($p->pencatat),
            ...$this->capWaktuWib($p),
        ];
    }
}
