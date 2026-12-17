<?php

namespace App\Services\Perjalanan;

use App\Models\JadwalDistribusi;
use App\Models\TitikLayanan;
use Carbon\Carbon;
use Carbon\CarbonInterface;

/**
 * Kalkulator estimasi tiba dan penyusun pesan keberangkatan perjalanan mobil (FR-12).
 */
class EstimasiPerjalanan
{
    public const SUMBER_MANUAL = 'manual';

    public const SUMBER_JARAK = 'jarak';

    public const SUMBER_JADWAL = 'jadwal';

    public const SUMBER_DEFAULT = 'default';

    public function zona(): string
    {
        return (string) config('operasional.timezone', 'Asia/Jakarta');
    }

    public function sekarang(): Carbon
    {
        return Carbon::now($this->zona());
    }

    public function normalisasiWaktu(?CarbonInterface $waktu = null): Carbon
    {
        return $waktu !== null
            ? Carbon::instance($waktu)->setTimezone($this->zona())
            : $this->sekarang();
    }

    /**
     * @return array{menit: int, tiba: Carbon, sumber: string}
     */
    public function hitung(JadwalDistribusi $jadwal, TitikLayanan $titik, CarbonInterface $berangkat, ?int $manualMenit = null): array
    {
        $berangkat = $this->normalisasiWaktu($berangkat);
        $cfg = config('operasional.perjalanan');

        if ($manualMenit !== null) {
            $menit = $manualMenit;
            $sumber = self::SUMBER_MANUAL;
        } elseif ($titik->jarak_km !== null && (float) $titik->jarak_km > 0) {
            $kecepatan = max(1.0, (float) $cfg['kecepatan_rata_rata_kmj']);
            $menit = (int) ceil(((float) $titik->jarak_km / $kecepatan) * 60) + (int) $cfg['buffer_menit'];
            $sumber = self::SUMBER_JARAK;
        } elseif (($selisih = $this->selisihJadwal($jadwal)) !== null) {
            $menit = $selisih;
            $sumber = self::SUMBER_JADWAL;
        } else {
            $menit = (int) $cfg['durasi_default_menit'];
            $sumber = self::SUMBER_DEFAULT;
        }

        if ($sumber !== self::SUMBER_MANUAL) {
            $menit = max((int) $cfg['durasi_minimum_menit'], min((int) $cfg['durasi_maksimum_menit'], $menit));
        }

        return ['menit' => $menit, 'tiba' => $berangkat->copy()->addMinutes($menit), 'sumber' => $sumber];
    }

    /**
     * @return array{titik: TitikLayanan, berangkat: Carbon, estimasi: array{menit: int, tiba: Carbon, sumber: string}, pic: bool, pesan: string}
     */
    public function siapkanRencanaBerangkat(JadwalDistribusi $jadwal, ?CarbonInterface $berangkat, ?int $manualMenit): array
    {
        $titik = $jadwal->titikLayanan;
        $waktuBerangkat = $this->normalisasiWaktu($berangkat);
        $estimasi = $this->hitung($jadwal, $titik, $waktuBerangkat, $manualMenit);

        return [
            'titik' => $titik,
            'berangkat' => $waktuBerangkat,
            'estimasi' => $estimasi,
            'pic' => $titik->picTerhubung(),
            'pesan' => $this->susunPesan($jadwal, $waktuBerangkat, $estimasi),
        ];
    }

    /**
     * @param  array{menit: int, tiba: Carbon, sumber: string}  $estimasi
     */
    public function susunPesan(JadwalDistribusi $jadwal, CarbonInterface $berangkat, array $estimasi): string
    {
        $kendaraan = $jadwal->armada?->plat_nomor !== null ? 'Mobil '.$jadwal->armada->plat_nomor : 'Mobil SPPG';

        return sprintf(
            '%s berangkat menuju %s pukul %s WIB, estimasi tiba %s WIB (%d menit).',
            $kendaraan,
            $jadwal->titikLayanan->nama,
            $berangkat->format('H:i'),
            $estimasi['tiba']->format('H:i'),
            $estimasi['menit'],
        );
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
