<?php

namespace App\Services\LaporanBgn;

use App\Enums\SubKategoriPengeluaran;
use App\Models\Sppg;
use Carbon\CarbonImmutable;

/** Penyusun Lampiran 30c/30d-A (ringkasan keuangan). */
final class PenyusunRingkasanBgn extends PenyusunLaporanBgn
{
    /**
     * @param  list<array<string, string>>  $peringatan
     * @return array<string, mixed>
     */
    public function susun(KonteksLaporanBgn $konteks, array &$peringatan): array
    {
        $sppg = $konteks->sppg;
        $keuangan = $this->rincianKeuangan($konteks);

        if ($keuangan['peringatan'] !== null) {
            $peringatan[] = $this->pesanSaldo($keuangan['peringatan']);
        }

        return [
            'pelapor' => $this->pelapor($sppg),
            'rincian_keuangan' => $this->rincianTampil($keuangan),
            'keterangan' => $this->keterangan($keuangan, $sppg),
            'insentif_fasilitas_acuan' => $keuangan['insentif_fasilitas'],
        ];
    }

    /** @return array<string, mixed> */
    private function pelapor(Sppg $sppg): array
    {
        return [
            'nama' => $sppg->nama_ketua_yayasan,
            'jabatan' => 'Ketua/Mewakili',
            'yayasan' => $sppg->mitra_yayasan,
            'sppg' => $sppg->nama,
        ] + $this->wilayahPelapor($sppg);
    }

    /** @return array<string, mixed> */
    private function wilayahPelapor(Sppg $sppg): array
    {
        return [
            'id_sppg' => $sppg->id_sppg_bgn,
            'kecamatan' => $sppg->kecamatan,
            'kab_kota' => $sppg->kab_kota,
            'provinsi' => $sppg->provinsi,
        ];
    }

    /**
     * @param  array<string, mixed>  $keuangan
     * @return array<string, mixed>
     */
    private function rincianTampil(array $keuangan): array
    {
        $r = $keuangan['realisasi'];

        return [
            'saldo_awal' => $keuangan['saldo_awal'],
            'dana_pemasukan_total' => $keuangan['dana_pemasukan_total'],
            'realisasi_anggaran' => [
                'bahan_baku' => $r['bahan_baku'],
                'operasional' => $r['operasional'],
                'insentif_fasilitas' => $r['insentif_fasilitas'],
                'total' => $r['total'],
            ],
            'sisa_anggaran_total' => $keuangan['sisa_anggaran'],
        ];
    }

    /**
     * @param  array<string, mixed>  $keuangan
     * @return array<string, mixed>
     */
    private function keterangan(array $keuangan, Sppg $sppg): array
    {
        $r = $keuangan['realisasi'];

        return [
            'kalimat_pembuka' => 'Dana yang telah digunakan sesuai dengan kebutuhan kegiatan yang telah direncanakan dengan rincian sebagai berikut:',
            'bahan_baku' => $r['jumlah_transaksi']['bahan_baku'] === 0
                ? 'Tidak ada realisasi belanja bahan baku.'
                : "Belanja bahan baku pangan ({$r['jumlah_transaksi']['bahan_baku']} transaksi) sebesar ".$this->rupiah($r['bahan_baku']).'.',
            'operasional' => $this->keteranganOperasional($r),
            'insentif_fasilitas' => $this->keteranganInsentif($keuangan),
            'no_rekening_va' => $sppg->no_va,
            'sisa_dana_dialihkan' => 'Sisa dana sebesar '.$this->rupiah($keuangan['sisa_anggaran']).' akan dialihkan ke periode selanjutnya. Pengalihan sisa dana ini bertujuan untuk mendukung kegiatan yang telah direncanakan pada periode selanjutnya.',
        ];
    }

    /** @param array<string, mixed> $r realisasi */
    private function keteranganOperasional(array $r): string
    {
        $ops = [];

        foreach (SubKategoriPengeluaran::cases() as $sub) {
            if ($r['per_sub'][$sub->value]['jumlah'] > 0) {
                $ops[] = $sub->label().' '.$this->rupiah($r['per_sub'][$sub->value]['jumlah']);
            }
        }

        return $ops === [] ? 'Tidak ada realisasi biaya operasional.' : implode('; ', $ops).'.';
    }

    /** @param array<string, mixed> $keuangan */
    private function keteranganInsentif(array $keuangan): string
    {
        $insentif = $keuangan['insentif_fasilitas'];

        return 'Biaya insentif fasilitas SPPG tercatat '.$this->rupiah($keuangan['realisasi']['insentif_fasilitas']).sprintf(
            ' (acuan: %d hari operasional dihitung x %s per hari, maksimal %d hari per minggu = %s).',
            $insentif['hari_dihitung'], $this->rupiah($insentif['per_hari']), $insentif['maks_hari_minggu'], $this->rupiah($insentif['nilai_acuan']),
        );
    }

    private function rupiah(int $n): string
    {
        return 'Rp'.number_format($n, 0, ',', '.');
    }


    /**
     * Rincian keuangan satu periode (30c dan 30d-A memakai angka yang sama dengan 30d-B).
     *
     * @return array<string, mixed>
     */
    private function rincianKeuangan(KonteksLaporanBgn $konteks): array
    {
        [$sppg, $awal, $akhir] = [$konteks->sppg, $konteks->awal(), $konteks->akhir()];
        $sppgId = $konteks->sppgId();
        $saldoAwal = $this->agregasi->keuangan->saldoAwalPeriode($sppg, $awal);
        $pengeluaran = $this->agregasi->keuangan->pengeluaran($sppgId, $awal, $akhir);
        $realisasi = $this->agregasi->keuangan->realisasi($pengeluaran);
        $pemasukan = $this->agregasi->keuangan->pencairan($sppgId, $awal, $akhir)->sum(fn ($c) => RingkasanKeuanganService::rupiah($c->nominal));
        $pengaturan = $sppg->pengaturanAnggaran();

        $operasional = $this->hariOperasional($this->agregasi->porsi->perTanggal($sppgId, $awal, $akhir), $pengeluaran);

        return [
            'saldo_awal' => $saldoAwal['saldo'],
            'peringatan' => $saldoAwal['peringatan'],
            'dana_pemasukan_total' => $pemasukan,
            'realisasi' => $realisasi,
            'sisa_anggaran' => $saldoAwal['saldo'] + $pemasukan - $realisasi['total'],
            'insentif_fasilitas' => $this->insentifAcuan($operasional, $pengaturan),
        ];
    }

    /**
     * Acuan insentif fasilitas: hari operasional dihitung maksimal per minggu.
     *
     * @param  array<string, bool>  $operasional
     * @param  array<string, int>  $pengaturan
     * @return array<string, int>
     */
    private function insentifAcuan(array $operasional, array $pengaturan): array
    {
        $perPekan = [];

        foreach (array_keys(array_filter($operasional)) as $tanggal) {
            $pekan = CarbonImmutable::parse($tanggal)->startOfWeek()->toDateString();
            $perPekan[$pekan] = ($perPekan[$pekan] ?? 0) + 1;
        }

        $dihitung = array_sum(array_map(fn (int $n) => min($n, $pengaturan['insentif_fasilitas_maks_hari_minggu']), $perPekan));

        return [
            'hari_operasional' => count(array_filter($operasional)),
            'hari_dihitung' => $dihitung,
            'per_hari' => $pengaturan['insentif_fasilitas_per_hari'],
            'maks_hari_minggu' => $pengaturan['insentif_fasilitas_maks_hari_minggu'],
            'nilai_acuan' => $dihitung * $pengaturan['insentif_fasilitas_per_hari'],
        ];
    }
}
