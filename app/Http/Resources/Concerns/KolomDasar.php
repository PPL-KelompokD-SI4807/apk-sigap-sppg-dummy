<?php

namespace App\Http\Resources\Concerns;

use Illuminate\Database\Eloquent\Model;

/**
 * Kolom dasar yang sama di hampir semua Resource: identitas tenant, cap waktu,
 * dan ringkasan relasi {id, nama}. Urutan kunci dipertahankan persis seperti
 * penulisan manual sebelumnya (dipakai lewat spread di posisi yang sama).
 */
trait KolomDasar
{
    /** @return array{id: mixed, sppg_id: mixed} */
    protected function identitasSppg(Model $model): array
    {
        return ['id' => $model->id, 'sppg_id' => $model->sppg_id];
    }

    /** @return array{created_at: ?string, updated_at: ?string} */
    protected function capWaktu(Model $model): array
    {
        return [
            'created_at' => $model->created_at?->toIso8601String(),
            'updated_at' => $model->updated_at?->toIso8601String(),
        ];
    }

    /** Ringkasan relasi bernama: {id, nama} atau null bila relasi kosong. */
    protected function referensiNama(?Model $model): ?array
    {
        return $model === null ? null : ['id' => $model->id, 'nama' => $model->nama];
    }

    /** Ringkasan pengguna pencatat/pemeriksa: {id, name} atau null. */
    protected function referensiPengguna(?Model $model): ?array
    {
        return $model === null ? null : ['id' => $model->id, 'name' => $model->name];
    }

    /**
     * Ringkasan jadwal produksi yang tertanam di Resource log produksi dan
     * pemeriksaan mutu. $denganTarget hanya untuk log produksi (target porsi).
     *
     * @return array<string, mixed>|null
     */
    protected function ringkasanJadwalProduksi(?Model $jadwal, bool $denganTarget = false): ?array
    {
        if ($jadwal === null) {
            return null;
        }

        $ringkasan = [
            'id' => $jadwal->id,
            'tanggal_produksi' => $jadwal->tanggal_produksi?->toDateString(),
        ];

        if ($denganTarget) {
            $ringkasan['target_porsi'] = $jadwal->target_porsi;
        }

        $ringkasan['status'] = $jadwal->status?->value;
        $ringkasan['menu'] = $this->menuJadwal($jadwal);

        return $ringkasan;
    }

    /** @return array{id: mixed, nama_menu: mixed}|null */
    private function menuJadwal(Model $jadwal): ?array
    {
        $menu = $jadwal->relationLoaded('menu') ? $jadwal->menu : null;

        return $menu === null ? null : ['id' => $menu->id, 'nama_menu' => $menu->nama_menu];
    }
}
