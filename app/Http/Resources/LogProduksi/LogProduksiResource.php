<?php

namespace App\Http\Resources\LogProduksi;

use App\Http\Resources\Concerns\KolomDasar;
use App\Http\Resources\LampiranResource;
use App\Models\LogProduksi;
use App\Support\PetaHak;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin LogProduksi */
class LogProduksiResource extends JsonResource
{
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var LogProduksi $l */
        $l = $this->resource;
        $jadwal = $l->relationLoaded('jadwalProduksi') ? $l->jadwalProduksi : null;
        $target = $jadwal?->target_porsi;
        $selisih = $target === null ? null : $l->realisasi_porsi - $target;

        return [
            ...$this->identitasSppg($l),
            'jadwal_produksi_id' => $l->jadwal_produksi_id,
            'jadwal' => $this->whenLoaded('jadwalProduksi', fn () => $this->ringkasanJadwalProduksi($jadwal, denganTarget: true)),
            'kode_batch' => $l->kode_batch,
            'realisasi_porsi' => $l->realisasi_porsi,
            'porsi_food_sample' => $l->porsi_food_sample,
            'porsi_uji_organoleptik' => $l->porsi_uji_organoleptik,
            'target_porsi' => $target,
            'selisih_porsi' => $selisih,
            'persentase_capaian' => $target ? round($l->realisasi_porsi / $target * 100, 1) : null,
            'peringatan' => $this->peringatan($l, $target, $selisih),
            'sisa_makanan_kg' => (float) $l->sisa_makanan_kg,
            'waktu_mulai' => $l->waktu_mulai === null ? null : substr((string) $l->waktu_mulai, 0, 5),
            'jam_selesai' => $l->jam_selesai === null ? null : substr((string) $l->jam_selesai, 0, 5),
            'kendala' => $l->kendala,
            'lampiran' => LampiranResource::collection($this->whenLoaded('lampirans', fn () => $l->lampirans, [])),
            'dicatat_oleh' => $l->dicatat_oleh,
            'pencatat' => $this->whenLoaded('pencatat', fn () => $l->pencatat?->name),
            'izin' => PetaHak::izin($request->user(), $l, ['ubah' => 'update', 'hapus' => 'delete']),
            'versi' => (int) $l->versi,
            ...$this->capWaktu($l),
        ];
    }

    private function peringatan(LogProduksi $l, ?int $target, ?int $selisih): ?string
    {
        return match (true) {
            $selisih === null || $selisih === 0 => null,
            $selisih < 0 => sprintf('Realisasi %d porsi kurang %d dari target %d.', $l->realisasi_porsi, abs($selisih), $target),
            default => sprintf('Realisasi %d porsi melebihi target %d sebanyak %d.', $l->realisasi_porsi, $target, $selisih),
        };
    }
}
