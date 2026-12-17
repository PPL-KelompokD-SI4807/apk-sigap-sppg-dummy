<?php

namespace App\Http\Resources\Jadwal;

use App\Enums\HasilMutu;
use App\Enums\StatusJadwalDistribusi;
use App\Enums\StatusJadwalProduksi;
use App\Enums\StatusPersetujuanMenu;
use App\Http\Resources\Concerns\KolomDasar;
use App\Models\JadwalProduksi;
use App\Support\PetaHak;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin JadwalProduksi */
class JadwalProduksiResource extends JsonResource
{
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var JadwalProduksi $j */
        $j = $this->resource;
        $mutu = $j->relationLoaded('pemeriksaanTerbaru') ? $j->pemeriksaanTerbaru : $j->pemeriksaanMutuTerbaru();

        return [
            ...$this->identitasSppg($j),
            'menu_id' => $j->menu_id,
            'menu' => $this->whenLoaded('menu', fn () => $this->menu($j)),
            // R-06b-2 (S2): dihitung saat baca dari status menu sekarang; true = menu kembali ke draf/ditolak
            // setelah dijadwalkan, jadwal tidak dapat dimasak sebelum menu disetujui lagi.
            'menu_belum_disetujui' => $j->menu === null || $j->menu->status_persetujuan !== StatusPersetujuanMenu::Disetujui,
            'dibuat_oleh' => $j->dibuat_oleh,
            'tanggal_produksi' => $j->tanggal_produksi?->toDateString(),
            'jam_mulai_masak' => $j->jam_mulai_masak === null ? null : substr((string) $j->jam_mulai_masak, 0, 5),
            'target_porsi' => $j->target_porsi,
            'status' => $j->status?->value,
            'status_label' => $j->status?->label(),
            'catatan' => $j->catatan,
            'porsi_terjadwal_distribusi' => $this->when(
                $j->getAttribute('porsi_terjadwal_distribusi') !== null || $j->relationLoaded('jadwalDistribusis'),
                fn () => $this->porsiTerjadwalDistribusi($j),
            ),
            'status_mutu' => $mutu?->hasil?->value,
            'layak_distribusi' => $mutu?->hasil === HasilMutu::Layak,
            'izin' => $this->izin($request, $j),
            'versi' => (int) $j->versi,
            ...$this->capWaktu($j),
        ];
    }

    /**
     * Hak (Policy) DAN keadaan dari atribut record: jadwal hanya dapat dihapus pada status direncanakan/dibatalkan.
     * Syarat relasional (sudah ada log/distribusi aktif) butuh query dan tetap ditegakkan service (422).
     *
     * @return array<string, bool>
     */
    private function izin(Request $request, JadwalProduksi $j): array
    {
        $izin = PetaHak::izin($request->user(), $j, ['ubah' => 'update', 'hapus' => 'delete']);
        $izin['hapus'] = $izin['hapus'] && in_array($j->status, [StatusJadwalProduksi::Direncanakan, StatusJadwalProduksi::Dibatalkan], true);

        return $izin;
    }

    /** @return array<string, mixed>|null */
    private function menu(JadwalProduksi $j): ?array
    {
        $menu = $j->menu;

        return $menu === null ? null : [
            'id' => $menu->id,
            'nama_menu' => $menu->nama_menu,
            'kelompok_sasaran' => $menu->kelompok_sasaran?->value,
            'status_persetujuan' => $menu->status_persetujuan?->value,
        ];
    }

    private function porsiTerjadwalDistribusi(JadwalProduksi $j): int
    {
        return (int) ($j->getAttribute('porsi_terjadwal_distribusi')
            ?? $j->jadwalDistribusis->where('status', '!=', StatusJadwalDistribusi::Dibatalkan)->sum('jumlah_porsi'));
    }
}
