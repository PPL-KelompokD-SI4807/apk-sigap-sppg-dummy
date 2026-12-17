<?php

namespace App\Http\Resources\MenuGizi;

use App\Http\Resources\Concerns\KolomDasar;
use App\Models\Menu;
use App\Services\Gizi\GiziService;
use App\Support\Rbac;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Menu */
class MenuResource extends JsonResource
{
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Menu $m */
        $m = $this->resource;

        return [
            ...$this->identitasSppg($m),
            'nama_menu' => $m->nama_menu,
            'kelompok_sasaran' => $m->kelompok_sasaran?->value,
            'kelompok_sasaran_label' => $m->kelompok_sasaran?->label(),
            'tanggal_sajian' => $m->tanggal_sajian?->toDateString(),
            'siklus' => $m->siklus,
            'energi_kkal' => (float) $m->energi_kkal,
            'protein_g' => (float) $m->protein_g,
            'lemak_g' => (float) $m->lemak_g,
            'karbohidrat_g' => (float) $m->karbohidrat_g,
            'serat_g' => (float) $m->serat_g,
            'catatan' => $m->catatan,
            'status_persetujuan' => $m->status_persetujuan?->value,
            'status_persetujuan_label' => $m->status_persetujuan?->label(),
            'versi' => (int) $m->versi,
            // Memuat biaya/total/catatan keputusan investor: hanya peran dengan hak R `persetujuan-menu` (S1b).
            'pengajuan_terakhir' => $this->when($m->relationLoaded('pengajuanTerakhir') && Rbac::can($request->user(), 'persetujuan-menu', 'R'), fn () => $this->pengajuanTerakhir($m)),
            'jumlah_bahan' => $this->when($m->bahan_bakus_count !== null, fn () => (int) $m->bahan_bakus_count),
            'bahan' => $this->whenLoaded('bahanBakus', fn () => $this->bahan($m)),
            'peringatan_gizi' => $this->when(
                $m->relationLoaded('bahanBakus'),
                fn () => app(GiziService::class)->peringatan($m),
            ),
            ...$this->capWaktu($m),
        ];
    }

    /** @return array<string, mixed>|null */
    private function pengajuanTerakhir(Menu $m): ?array
    {
        $pengajuan = $m->pengajuanTerakhir;

        return $pengajuan === null ? null : [
            'id' => $pengajuan->id,
            'nomor' => $pengajuan->nomor,
            'menu_versi' => $pengajuan->menu_versi,
            'status' => $pengajuan->status->value,
            'biaya_per_porsi' => (float) $pengajuan->biaya_per_porsi,
            'jumlah_porsi' => $pengajuan->jumlah_porsi,
            'total_biaya' => (float) $pengajuan->total_biaya,
            'diajukan_pada' => $pengajuan->diajukan_pada?->toIso8601String(),
            'diputuskan_pada' => $pengajuan->diputuskan_pada?->toIso8601String(),
            'catatan_keputusan' => $pengajuan->catatan_keputusan,
        ];
    }

    /** @return \Illuminate\Support\Collection<int, array<string, mixed>> */
    private function bahan(Menu $m): \Illuminate\Support\Collection
    {
        return $m->bahanBakus->map(fn ($b) => [
            'bahan_baku_id' => $b->id,
            'nama' => $b->nama,
            'satuan' => $b->satuan,
            'gram_per_porsi' => (float) $b->pivot->gram_per_porsi,
        ])->values();
    }
}
