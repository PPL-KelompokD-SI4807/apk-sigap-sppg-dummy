<?php

namespace App\Services\Perjalanan;

use App\Events\PerjalananTerlambat;
use App\Models\NotifikasiPerjalanan;
use App\Models\Scopes\SppgScope;
use Carbon\Carbon;

/**
 * Tandai perjalanan aktif yang estimasinya terlewati. Sekali per perjalanan (penanda
 * terlambat_dideteksi_pada di-set atomik sehingga pemindai paralel tidak menggandakan event).
 */
final class DetektorKeterlambatanPerjalanan
{
    /** @return int jumlah perjalanan yang baru ditandai terlambat */
    public function deteksi(Carbon $sekarang): int
    {
        $jumlah = 0;

        foreach ($this->idsTerlambat($sekarang) as $id) {
            if ($this->tandai($id, $sekarang)) {
                $jumlah++;
            }
        }

        return $jumlah;
    }

    /** @return iterable<int> */
    private function idsTerlambat(Carbon $sekarang): iterable
    {
        return NotifikasiPerjalanan::query()->withoutGlobalScope(SppgScope::class)
            ->aktif()
            ->whereNull('terlambat_dideteksi_pada')
            ->where('estimasi_tiba', '<', $sekarang)
            ->orderBy('id')
            ->pluck('id');
    }

    private function tandai(int $id, Carbon $sekarang): bool
    {
        $diperbarui = NotifikasiPerjalanan::query()->withoutGlobalScope(SppgScope::class)
            ->whereKey($id)
            ->aktif()
            ->whereNull('terlambat_dideteksi_pada')
            ->update(['terlambat_dideteksi_pada' => $sekarang]);

        if ($diperbarui !== 1) {
            return false;
        }

        $notifikasi = NotifikasiPerjalanan::query()->withoutGlobalScope(SppgScope::class)->with('titikLayanan')->find($id);

        if ($notifikasi === null) {
            return false;
        }

        event(PerjalananTerlambat::dari($notifikasi));

        return true;
    }
}
