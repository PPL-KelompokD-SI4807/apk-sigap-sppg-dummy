<?php

namespace App\Services\Perjalanan;

use App\Models\JadwalDistribusi;
use App\Models\TitikLayanan;
use Carbon\Carbon;

/**
 * Estimasi tiba perjalanan (zona waktu config('operasional.timezone') = Asia/Jakarta):
 *   1. manual   : estimasi_menit dari input pengguna;
 *   2. jarak    : ceil(jarak_km / kecepatan_rata_rata_kmj * 60) + buffer_menit (jarak_km > 0);
 *   3. jadwal   : jam_rencana_tiba - jam_berangkat pada jadwal distribusi (bila positif);
 *   4. default  : durasi_default_menit.
 *   Sumber 2-4 dibatasi ke [durasi_minimum_menit, durasi_maksimum_menit].
 *   estimasi_tiba = waktu_berangkat + durasi_menit.
 */
final class PenghitungEstimasiPerjalanan
{
    public function __construct(private readonly string $zona) {}

    public function hitung(JadwalDistribusi $jadwal, TitikLayanan $titik, MasukanEstimasi $masukan): EstimasiTiba
    {
        $berangkat = Carbon::instance($masukan->berangkat)->setTimezone($this->zona);
        $cfg = config('operasional.perjalanan');

        if ($masukan->manualMenit !== null) {
            $menit = $masukan->manualMenit;
            $sumber = EstimasiTiba::SUMBER_MANUAL;
        } elseif ($titik->jarak_km !== null && (float) $titik->jarak_km > 0) {
            $menit = $this->menitDariJarak($titik, $cfg);
            $sumber = EstimasiTiba::SUMBER_JARAK;
        } elseif (($selisih = $this->selisihJadwal($jadwal)) !== null) {
            $menit = $selisih;
            $sumber = EstimasiTiba::SUMBER_JADWAL;
        } else {
            $menit = (int) $cfg['durasi_default_menit'];
            $sumber = EstimasiTiba::SUMBER_DEFAULT;
        }

        if ($sumber !== EstimasiTiba::SUMBER_MANUAL) {
            $menit = max((int) $cfg['durasi_minimum_menit'], min((int) $cfg['durasi_maksimum_menit'], $menit));
        }

        return new EstimasiTiba($menit, $berangkat->copy()->addMinutes($menit), $sumber);
    }

    public function susunPesan(JadwalDistribusi $jadwal, TitikLayanan $titik, RencanaBerangkat $rencana): string
    {
        return sprintf(
            '%s berangkat menuju %s pukul %s WIB, estimasi tiba %s WIB (%d menit).',
            $this->namaKendaraan($jadwal),
            $titik->nama,
            $rencana->jamBerangkat(),
            $rencana->jamTiba(),
            $rencana->estimasi->menit,
        );
    }

    /** @param array<string, mixed> $cfg */
    private function menitDariJarak(TitikLayanan $titik, array $cfg): int
    {
        $kecepatan = max(1.0, (float) $cfg['kecepatan_rata_rata_kmj']);

        return (int) ceil(((float) $titik->jarak_km / $kecepatan) * 60) + (int) $cfg['buffer_menit'];
    }

    private function namaKendaraan(JadwalDistribusi $jadwal): string
    {
        return $jadwal->armada?->plat_nomor !== null ? 'Mobil '.$jadwal->armada->plat_nomor : 'Mobil SPPG';
    }

    private function selisihJadwal(JadwalDistribusi $jadwal): ?int
    {
        if (blank($jadwal->jam_berangkat) || blank($jadwal->jam_rencana_tiba)) {
            return null;
        }

        $mulai = Carbon::parse('1970-01-01 '.$jadwal->jam_berangkat);
        $tiba = Carbon::parse('1970-01-01 '.$jadwal->jam_rencana_tiba);
        $selisih = (int) $mulai->diffInMinutes($tiba, false);

        return $selisih > 0 ? $selisih : null;
    }
}
