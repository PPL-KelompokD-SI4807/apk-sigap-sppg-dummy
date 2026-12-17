<?php

namespace App\Http\Resources;

use App\Http\Resources\Concerns\FormatsWib;
use App\Http\Resources\Concerns\KolomDasar;
use App\Models\NotifikasiPerjalanan;
use App\Models\TitikLayanan;
use App\Support\PetaHak;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin NotifikasiPerjalanan */
class NotifikasiPerjalananResource extends JsonResource
{
    use FormatsWib, KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $titik = $this->titikLayanan;

        return [
            ...$this->identitasSppg($this->resource),
            'jadwal_distribusi_id' => $this->jadwal_distribusi_id,
            'titik_layanan' => $this->titikLayanan($titik),
            'status' => $this->status_perjalanan->value,
            'status_label' => $this->status_perjalanan->label(),
            'status_kirim' => $this->status_kirim->value,
            'dialihkan_ke_kepala' => $this->dialihkan_ke_kepala,
            'dipicu_oleh' => $this->referensiPengguna($this->pemicu),
            ...$this->waktu(),
            'pesan' => $this->pesan,
            'izin' => $this->izin($request),
            'created_at' => $this->wib($this->created_at),
        ];
    }

    /**
     * Hak ubah status = Policy `ubahStatus` (C notifikasi-perjalanan, SPPG sama, relawan hanya miliknya)
     * dan perjalanan belum final (tiba/dibatalkan tidak punya transisi lanjutan).
     *
     * @return array<string, bool>
     */
    private function izin(Request $request): array
    {
        $izin = PetaHak::izin($request->user(), $this->resource, ['ubah_status' => 'ubahStatus']);
        $izin['ubah_status'] = $izin['ubah_status'] && $this->status_perjalanan->transisiValid() !== [];

        return $izin;
    }

    /** @return array<string, mixed>|null */
    private function titikLayanan(?TitikLayanan $titik): ?array
    {
        return $titik === null ? null : [
            'id' => $titik->id,
            'nama' => $titik->nama,
            'pic_nama' => $titik->pic_nama,
            'pic_terhubung' => $titik->picTerhubung(),
        ];
    }

    /** @return array<string, mixed> */
    private function waktu(): array
    {
        return [
            'waktu_berangkat' => $this->wib($this->waktu_berangkat),
            'estimasi_tiba' => $this->wib($this->estimasi_tiba),
            'estimasi_menit' => $this->estimasi_menit,
            'estimasi_sumber' => $this->estimasi_sumber,
            'waktu_tiba' => $this->wib($this->waktu_tiba),
            'waktu_dibatalkan' => $this->wib($this->waktu_dibatalkan),
            'alasan_batal' => $this->alasan_batal,
            'terlambat' => $this->isTerlambat(),
            'terlambat_dideteksi_pada' => $this->wib($this->terlambat_dideteksi_pada),
        ];
    }
}
