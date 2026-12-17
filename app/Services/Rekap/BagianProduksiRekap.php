<?php

namespace App\Services\Rekap;

use App\Enums\HasilMutu;
use App\Enums\StatusJadwalProduksi;
use App\Models\JadwalProduksi;
use App\Models\LogProduksi;
use App\Models\PemeriksaanMutu;
use Carbon\Carbon;

/** Bagian produksi + mutu rekap harian satu SPPG. */
final class BagianProduksiRekap
{
    /** @return array<string, mixed> */
    public function produksi(int $sppgId, Carbon $t): array
    {
        $jadwal = KueriRekap::untuk(JadwalProduksi::class, $sppgId)
            ->whereDate('tanggal_produksi', $t->toDateString())
            ->where('status', '!=', StatusJadwalProduksi::Dibatalkan->value)
            ->get(['id', 'target_porsi']);
        $ids = $jadwal->pluck('id')->all();

        $agregat = $this->agregatLog($sppgId, $ids);

        return [
            'porsi' => $this->ringkasanPorsi($ids, (int) $jadwal->sum('target_porsi'), $agregat),
            'mutu' => $this->ringkasanMutu($sppgId, $ids),
            'sisa_makanan_kg' => round($agregat[1], 2),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @param  array{0: int, 1: float, 2: int}  $agregat
     * @return array<string, int|float>
     */
    private function ringkasanPorsi(array $ids, int $target, array $agregat): array
    {
        [$realisasi, , $denganLog] = $agregat;

        return [
            'jumlah_jadwal' => count($ids),
            'target' => $target,
            'realisasi' => $realisasi,
            'capaian_persen' => $target > 0 ? round($realisasi / $target * 100, 2) : 0.0,
            'jadwal_tanpa_log' => count($ids) - $denganLog,
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array<string, int>
     */
    private function ringkasanMutu(int $sppgId, array $ids): array
    {
        $terbaru = $this->mutuTerbaru($sppgId, $ids);
        $layak = count(array_filter($terbaru, fn ($h) => $h === HasilMutu::Layak));

        return [
            'batch' => count($ids),
            'layak' => $layak,
            'tidak_layak' => count($terbaru) - $layak,
            'belum_diperiksa' => count($ids) - count($terbaru),
        ];
    }

    /**
     * @param  list<int>  $ids
     * @return array{0: int, 1: float, 2: int} [realisasi porsi, sisa makanan kg, jadwal dengan log]
     */
    private function agregatLog(int $sppgId, array $ids): array
    {
        $log = KueriRekap::untuk(LogProduksi::class, $sppgId)->whereIn('jadwal_produksi_id', $ids);

        return [
            (int) (clone $log)->sum('realisasi_porsi'),
            (float) (clone $log)->sum('sisa_makanan_kg'),
            (clone $log)->distinct()->count('jadwal_produksi_id'),
        ];
    }

    /**
     * Hasil pemeriksaan TERBARU per batch.
     *
     * @param  list<int>  $ids
     * @return array<int, HasilMutu>
     */
    private function mutuTerbaru(int $sppgId, array $ids): array
    {
        $terbaru = [];

        foreach (KueriRekap::untuk(PemeriksaanMutu::class, $sppgId)->whereIn('jadwal_produksi_id', $ids)
            ->orderByDesc('waktu_pemeriksaan')->orderByDesc('id')->get(['jadwal_produksi_id', 'hasil']) as $p) {
            $terbaru[$p->jadwal_produksi_id] ??= $p->hasil;
        }

        return $terbaru;
    }
}
