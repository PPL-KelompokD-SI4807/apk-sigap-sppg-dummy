<?php

namespace App\Http\Resources\BuktiDistribusi;

use App\Http\Resources\Concerns\FormatsWib;
use App\Http\Resources\Concerns\KolomDasar;
use App\Http\Resources\LampiranResource;
use App\Models\BuktiDistribusi;
use App\Models\JadwalDistribusi;
use App\Models\Lampiran;
use App\Support\PetaHak;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Bukti distribusi. Jalur berkas internal (foto_path, berita_acara_path) tidak dikirim; klien
 * memakai `foto.url` / `berita_acara.url` (GET /api/v1/lampiran/{id}, Bearer token).
 *
 * @mixin BuktiDistribusi
 */
class BuktiDistribusiResource extends JsonResource
{
    use FormatsWib, KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var BuktiDistribusi $b */
        $b = $this->resource;
        $jadwal = $b->jadwalDistribusi;
        $dikirim = $jadwal?->jumlah_porsi;

        return [
            ...$this->identitasSppg($b),
            'jadwal_distribusi' => $this->jadwalDistribusi($jadwal),
            'porsi_dikirim' => $dikirim,
            'porsi_diterima' => $b->porsi_diterima,
            'selisih_porsi' => $dikirim === null ? null : $dikirim - (int) $b->porsi_diterima,
            'nama_pic' => $b->nama_pic,
            'no_berita_acara' => $b->no_berita_acara,
            'catatan_selisih' => $b->catatan_selisih,
            'catatan' => $b->catatan,
            ...$this->waktuDanLokasi($b),
            'foto' => $this->berkas($b->lampiranUntukPath($b->foto_path)),
            'berita_acara' => $this->berkas($b->lampiranUntukPath($b->berita_acara_path)),
            'lampiran' => LampiranResource::collection($b->relationLoaded('lampirans') ? $b->lampirans : $b->lampirans()->get()),
            'dicatat_oleh' => $this->referensiPengguna($b->pencatat),
            'izin' => PetaHak::izin($request->user(), $b, ['ubah' => 'update', 'hapus' => 'delete']),
            ...$this->capWaktuWib($b),
        ];
    }

    /** @return array<string, mixed>|null */
    private function jadwalDistribusi(?JadwalDistribusi $jadwal): ?array
    {
        return $jadwal === null ? null : [
            'id' => $jadwal->id,
            'tanggal_distribusi' => $jadwal->tanggal_distribusi?->toDateString(),
            'jam_rencana_tiba' => $jadwal->jam_rencana_tiba === null ? null : substr((string) $jadwal->jam_rencana_tiba, 0, 5),
            'status' => $jadwal->status?->value,
            'titik_layanan' => $this->referensiNama($jadwal->titikLayanan),
        ];
    }

    /** @return array<string, mixed>|null */
    private function berkas(?Lampiran $lampiran): ?array
    {
        return $lampiran === null ? null : [
            'lampiran_id' => $lampiran->id,
            'url' => $lampiran->url(),
            'mime' => $lampiran->mime,
            'ukuran' => $lampiran->ukuran,
        ];
    }

    /** @return array<string, mixed> */
    private function waktuDanLokasi(BuktiDistribusi $b): array
    {
        return [
            'waktu_berangkat' => $this->wib($b->waktu_berangkat),
            'waktu_tiba' => $this->wib($b->waktu_tiba),
            'acuan_tiba' => $this->wib($b->acuan_tiba),
            'waktu_ambil_foto' => $this->wib($b->waktu_ambil_foto),
            'terlambat' => (bool) $b->terlambat,
            'menit_keterlambatan' => $b->menit_keterlambatan,
            'latitude' => $b->latitude === null ? null : (float) $b->latitude,
            'longitude' => $b->longitude === null ? null : (float) $b->longitude,
        ];
    }
}
