<?php

namespace App\Services\Telegram\Bot\Layar;

use App\Models\RekapHarian;
use App\Models\User;
use App\Services\Rekap\DailySummaryService;
use App\Services\Telegram\Bot\BotAksiTulisService;
use App\Services\Telegram\Bot\BotLayar;
use App\Services\Telegram\Bot\BotLayarRegistry;
use App\Services\Telegram\Bot\BotLayarService;

/**
 * Rekap Harian (layar `rk`, /rekap): ringkasan hari ini dari DailySummaryService::hitung (sppg_id eksplisit, tanpa
 * cache; layar berat dijeda) + status rekap tersimpan terakhir lewat tool baca `cari_rekap_harian`. Tiap bagian
 * hanya disusun bila peran berhak membaca modulnya (aturan sama dengan BotNavigasi/BotLayarRegistry::hakRbac);
 * hanya hitungan, persentase, dan nominal. Tanpa nama orang, kontak, uraian, atau catatan rekap.
 */
final class LayarRekap extends LayarModulDasar
{
    public function __construct(
        private readonly DailySummaryService $harian,
        private readonly BotLayarService $layanan,
        private readonly BotAksiTulisService $tulis,
    ) {}

    public function id(): string
    {
        return 'rk';
    }

    public function modul(): ?string
    {
        return 'rekap-harian';
    }

    protected function judul(): string
    {
        return 'Rekap Harian';
    }

    protected function rute(): ?string
    {
        return '/rekap-harian';
    }

    public function jedaDetik(): int
    {
        return LayarKeuangan::jedaBerat();
    }

    public function izinkan(User $user, ?int $sppgId): bool
    {
        return $this->bolehLihat($user, RekapHarian::class);
    }

    public function render(User $user, ?int $sppgId, KonteksLayar $konteks): BotLayar
    {
        $rekapHarian = $this->harian->hitung((int) $sppgId);
        $baca = fn (string $modul): bool => BotLayarRegistry::hakRbac($user, $modul, 'R');
        $n = fn (mixed $nilai): string => FormatLayar::angka($nilai);
        $isi = ['Hari ini: '.self::e(FormatLayar::tanggal($rekapHarian['tanggal']))];

        if ($baca('jadwal')) {
            $porsi = $rekapHarian['porsi'];
            $baris = sprintf('Produksi: %s jadwal, target %s porsi', $n($porsi['jumlah_jadwal']), $n($porsi['target']));

            if ($baca('log-produksi')) {
                $baris .= sprintf(', realisasi %s (%s%%), %s jadwal belum ada log', $n($porsi['realisasi']), FormatLayar::angka($porsi['capaian_persen'], 1), $n($porsi['jadwal_tanpa_log']));
            }

            $isi[] = '- '.self::e($baris);
        }

        if ($baca('mutu')) {
            $mutu = $rekapHarian['mutu'];
            $isi[] = '- '.self::e(sprintf('Mutu: %s batch, %s layak, %s tidak layak, %s belum diperiksa', $n($mutu['batch']), $n($mutu['layak']), $n($mutu['tidak_layak']), $n($mutu['belum_diperiksa'])));
        }

        if ($baca('jadwal') || $baca('bukti-distribusi')) {
            $distribusi = $rekapHarian['distribusi'];
            $isi[] = '- '.self::e(sprintf('Distribusi: %s jadwal, %s tiba, %s terlambat, %s batal, %s belum selesai', $n($distribusi['total']), $n($distribusi['tiba']), $n($distribusi['terlambat']), $n($distribusi['batal']), $n($distribusi['belum_selesai'])));
        }

        if ($baca('bahan-baku')) {
            $stok = $rekapHarian['stok'];
            $isi[] = '- '.self::e(sprintf('Stok: %s menipis, %s segera kedaluwarsa, %s sudah kedaluwarsa', $n($stok['menipis']), $n($stok['akan_kedaluwarsa']), $n($stok['sudah_kedaluwarsa'])));
        }

        if ($baca('keluhan')) {
            $k = $rekapHarian['keluhan'];
            $isi[] = '- '.self::e(sprintf('Keluhan: %s baru hari ini (%s kritis), %s masih terbuka', $n($k['baru']), $n($k['kritis']), $n($k['terbuka'])));
        }

        if ($baca('keuangan')) {
            $keuangan = $rekapHarian['keuangan'];
            $isi[] = '- '.self::e(sprintf(
                'Keuangan %s: pencairan %s, pengeluaran hari ini %s, pengeluaran periode %s, sisa %s (serapan %s%%)',
                $keuangan['periode'],
                FormatLayar::rupiah($keuangan['pencairan_periode']),
                FormatLayar::rupiah($keuangan['pengeluaran_hari_ini']),
                FormatLayar::rupiah($keuangan['pengeluaran_periode']),
                FormatLayar::rupiah($keuangan['sisa_anggaran']),
                FormatLayar::angka($keuangan['serapan_persen'], 1),
            ));
        }

        $terakhir = $this->layanan->daftar($user, 'rekap_harian', [], ['tanggal', 'status_kirim'], 0);
        $rekap = $terakhir['baris'][0] ?? null;

        if ($rekap !== null) {
            $isi[] = '- '.self::e(sprintf('Rekap tersimpan terakhir: %s (%s)', FormatLayar::tanggal($rekap['tanggal'] ?? null), FormatLayar::label($rekap['status_kirim'] ?? null)));
        }

        // Aksi tulis berkonfirmasi (PR-3): hanya peran yang berhak (kepala_sppg); admin/investor/peran lain tanpa tombol.
        $tombol = $sppgId === null ? [] : $this->tulis->tombolRekap($user, $sppgId, $konteks);

        return $this->susun($konteks->untuk($user, $sppgId), $isi, OpsiSusunLayar::denganTombol($tombol));
    }
}
