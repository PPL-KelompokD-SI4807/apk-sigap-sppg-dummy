<?php

namespace App\Services\Keuangan;

use App\Events\AnggaranEvent;
use App\Events\AnggaranMelampaui;
use App\Events\AnggaranMencapai100;
use App\Events\AnggaranMencapai80;
use App\Models\PeringatanAnggaran;
use App\Models\Scopes\SppgScope;
use Illuminate\Support\Facades\DB;

/**
 * Event ambang anggaran 80%/100%/melampaui: dipancarkan SEKALI per (sppg, periode, ambang) lewat
 * insertOrIgnore pada indeks unik peringatan_anggarans. Edit/hapus pengeluaran tidak pernah
 * memancarkan ulang. Penanda hanya "dipersenjatai ulang" bila ANGGARAN berubah (pencairan
 * dibuat/diubah/dihapus) sehingga persen turun di bawah ambang.
 */
final class AmbangAnggaran
{
    /**
     * Pancarkan event ambang yang baru terlewati (sekali per periode). persenjataiUlang: hapus
     * penanda yang kondisinya tidak lagi terpenuhi (hanya saat anggaran berubah).
     *
     * @param  array<string, mixed>  $ringkasan  keluaran RingkasanAnggaran::ringkasan()
     */
    public function evaluasi(KonteksAmbang $konteks, array $ringkasan): void
    {
        $anggaran = $ringkasan['anggaran'];
        $terpakai = $ringkasan['terpakai'];
        $ambang80 = max(1, (int) config('operasional.keuangan.ambang_peringatan_persen', 80));

        $kondisi = [
            '80' => [$anggaran > 0 && $terpakai * 100 >= $anggaran * $ambang80, AnggaranMencapai80::class],
            '100' => [$anggaran > 0 && $terpakai >= $anggaran, AnggaranMencapai100::class],
            'melampaui' => [$anggaran > 0 && $terpakai > $anggaran, AnggaranMelampaui::class],
        ];

        if ($konteks->persenjataiUlang) {
            $this->persenjataiUlang($konteks, $kondisi);
        }

        $this->pancarkan($konteks, $kondisi, [
            'anggaran' => $anggaran, 'terpakai' => $terpakai, 'persen' => (float) ($ringkasan['persen'] ?? 0.0),
        ]);
    }

    /** @param array<string, array{0: bool, 1: class-string}> $kondisi */
    private function persenjataiUlang(KonteksAmbang $konteks, array $kondisi): void
    {
        $tidakBerlaku = array_keys(array_filter($kondisi, fn ($k) => ! $k[0]));

        if ($tidakBerlaku !== []) {
            PeringatanAnggaran::query()->withoutGlobalScope(SppgScope::class)
                ->where('sppg_id', $konteks->sppgId)->where('periode', $konteks->periode)
                ->whereIn('ambang', $tidakBerlaku)->delete();
        }
    }

    /**
     * @param  array<string, array{0: bool, 1: class-string}>  $kondisi
     * @param  array{anggaran: int, terpakai: int, persen: float}  $nilai
     */
    private function pancarkan(KonteksAmbang $konteks, array $kondisi, array $nilai): void
    {
        $sekarang = now();

        foreach ($kondisi as $ambang => [$terpenuhi, $kelas]) {
            if (! $terpenuhi) {
                continue;
            }

            $baru = DB::table('peringatan_anggarans')->insertOrIgnore([
                'sppg_id' => $konteks->sppgId,
                'periode' => $konteks->periode,
                'ambang' => (string) $ambang,
                'anggaran' => $nilai['anggaran'],
                'terpakai' => $nilai['terpakai'],
                'persen' => $nilai['persen'],
                'created_at' => $sekarang,
                'updated_at' => $sekarang,
            ]);

            if ($baru > 0) {
                /** @var class-string<AnggaranEvent> $kelas */
                event(new $kelas($konteks->sppgId, $konteks->periode, $nilai['anggaran'], $nilai['terpakai'], $nilai['persen']));
            }
        }
    }
}
