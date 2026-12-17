<?php

namespace App\Services\Rekap;

use App\Enums\StatusJadwalDistribusi;
use App\Enums\StatusKeluhan;
use App\Enums\StatusPersetujuanPengeluaran;
use App\Models\BahanBaku;
use App\Models\BuktiDistribusi;
use App\Models\FeedbackKeluhan;
use App\Models\JadwalDistribusi;
use App\Models\PencairanDana;
use App\Models\Pengeluaran;
use Carbon\Carbon;

/** Bagian distribusi, stok, keuangan, dan keluhan rekap harian satu SPPG. */
final class BagianOperasionalRekap
{
    /** @return array<string, int> */
    public function distribusi(int $sppgId, Carbon $t): array
    {
        $jadwal = KueriRekap::untuk(JadwalDistribusi::class, $sppgId)
            ->whereDate('tanggal_distribusi', $t->toDateString())
            ->get(['id', 'status']);

        $total = $jadwal->count();
        $tiba = $jadwal->where('status', StatusJadwalDistribusi::Diterima)->count();
        $batal = $jadwal->where('status', StatusJadwalDistribusi::Dibatalkan)->count();
        $terlambat = KueriRekap::untuk(BuktiDistribusi::class, $sppgId)
            ->whereIn('jadwal_distribusi_id', $jadwal->pluck('id')->all())
            ->where('terlambat', true)
            ->count();

        return [
            'total' => $total,
            'tiba' => $tiba,
            'terlambat' => $terlambat,
            'batal' => $batal,
            'belum_selesai' => $total - $tiba - $batal,
        ];
    }

    /** @return array<string, int> */
    public function stok(int $sppgId, Carbon $t): array
    {
        $hari = (int) config('operasional.rekap.hari_peringatan_kedaluwarsa', 3);
        $bahan = fn () => KueriRekap::untuk(BahanBaku::class, $sppgId);

        return [
            'menipis' => $bahan()->stokMenipis()->count(),
            'sudah_kedaluwarsa' => $bahan()->whereNotNull('kedaluwarsa_terdekat')
                ->whereDate('kedaluwarsa_terdekat', '<', $t->toDateString())->count(),
            'akan_kedaluwarsa' => $bahan()->whereNotNull('kedaluwarsa_terdekat')
                ->whereDate('kedaluwarsa_terdekat', '>=', $t->toDateString())
                ->whereDate('kedaluwarsa_terdekat', '<=', $t->copy()->addDays($hari)->toDateString())->count(),
        ];
    }

    /** @return array<string, mixed> */
    public function keuangan(int $sppgId, Carbon $t): array
    {
        $periode = $t->format('Y-m');
        $awal = $t->copy()->startOfMonth()->toDateString();

        $pencairan = KueriRekap::sen(KueriRekap::untuk(PencairanDana::class, $sppgId)
            ->where('periode', $periode)->whereDate('tanggal_cair', '<=', $t->toDateString())->sum('nominal'));
        // R-06b-2: hanya pengeluaran yang sudah disetujui investor yang dihitung (sejalan BudgetService).
        $pengeluaran = fn () => KueriRekap::untuk(Pengeluaran::class, $sppgId)->where('status_persetujuan', StatusPersetujuanPengeluaran::Disetujui->value);
        $periodeKeluar = KueriRekap::sen($pengeluaran()
            ->whereDate('tanggal', '>=', $awal)->whereDate('tanggal', '<=', $t->toDateString())->sum('nominal'));
        $hariIni = KueriRekap::sen($pengeluaran()
            ->whereDate('tanggal', $t->toDateString())->sum('nominal'));

        return [
            'periode' => $periode,
            'pencairan_periode' => KueriRekap::rupiah($pencairan),
            'pengeluaran_hari_ini' => KueriRekap::rupiah($hariIni),
            'pengeluaran_periode' => KueriRekap::rupiah($periodeKeluar),
            'sisa_anggaran' => KueriRekap::rupiah($pencairan - $periodeKeluar),
            'serapan_persen' => $pencairan > 0 ? round($periodeKeluar / $pencairan * 100, 2) : 0.0,
        ];
    }

    /** @return array<string, int> */
    public function keluhan(int $sppgId, Carbon $t): array
    {
        $keluhan = fn () => KueriRekap::untuk(FeedbackKeluhan::class, $sppgId);
        $hariIni = fn () => $keluhan()->whereDate('created_at', $t->toDateString());

        return [
            'baru' => $hariIni()->count(),
            'kritis' => $hariIni()->kritis()->count(),
            'terbuka' => $keluhan()->whereIn('status', StatusKeluhan::terbukaValues())
                ->whereDate('created_at', '<=', $t->toDateString())->count(),
        ];
    }
}
