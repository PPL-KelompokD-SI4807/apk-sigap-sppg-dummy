<?php

namespace App\Services\LaporanBgn;

use App\Enums\BarisSasaranBgn;
use App\Enums\SubKategoriPengeluaran;

/** Penyusun Lampiran 30b (laporan harian). */
final class PenyusunHarianBgn extends PenyusunLaporanBgn
{
    /**
     * @param  list<array<string, string>>  $peringatan
     * @return array<string, mixed>
     */
    public function susun(KonteksLaporanBgn $konteks, array &$peringatan): array
    {
        $sppg = $konteks->sppg;
        $tanggal = $konteks->awal();
        $sppgId = $konteks->sppgId();
        $pengaturan = $sppg->pengaturanAnggaran();
        $pengeluaran = $this->agregasi->keuangan->pengeluaran($sppgId, $tanggal, $tanggal);
        $realisasi = $this->agregasi->keuangan->realisasi($pengeluaran);
        $bb = $this->agregasi->keuangan->rincianBahanBaku($pengeluaran);
        $perTanggal = $this->agregasi->porsi->perTanggal($sppgId, $tanggal, $tanggal);
        $operasional = $this->hariOperasional($perTanggal, $pengeluaran)[$tanggal->toDateString()] ?? false;

        $sasaran = $this->sasaran($sppgId, $peringatan);

        $baris = $this->barisOperasional($realisasi);

        return [
            'tanggal' => $tanggal->toDateString(),
            'sasaran_penerima_manfaat' => $sasaran,
            'rincian_pembelanjaan' => [
                'bahan_baku_pangan' => $bb,
                'biaya_operasional' => ['baris' => $baris, 'total' => $realisasi['operasional']],
                'insentif_fasilitas' => [
                    'uraian' => 'Biaya Insentif Fasilitas SPPG',
                    'jumlah' => $realisasi['insentif_fasilitas'],
                    'acuan' => $operasional ? $pengaturan['insentif_fasilitas_per_hari'] : 0,
                    'keterangan' => $operasional ? 'Hari operasional' : 'Bukan hari operasional',
                ],
                'total_belanja' => $realisasi['total'],
            ],
        ];
    }

    /**
     * Blok sasaran penerima manfaat per baris BGN beserta totalnya.
     *
     * @param  list<array<string, string>>  $peringatan
     * @return array<string, mixed>
     */
    private function sasaran(int $sppgId, array &$peringatan): array
    {
        $rincian = $this->agregasi->penerima->rincianPerTitik($sppgId);
        $blok = ['peserta_didik' => [], 'non_peserta_didik' => []];

        foreach (BarisSasaranBgn::cases() as $baris) {
            $titik = array_values($rincian['rincian'][$baris->value]);
            $laki = array_sum(array_column($titik, 'laki_laki'));
            $perempuan = array_sum(array_column($titik, 'perempuan'));
            $tanpa = array_sum(array_column($titik, 'tanpa_jenis_kelamin'));

            $blok[$baris->pesertaDidik() ? 'peserta_didik' : 'non_peserta_didik'][] = [
                'baris' => $baris->value,
                'label' => $baris->labelHarian(),
                'rincian' => array_map(fn (array $t) => $t + ['jumlah' => $t['laki_laki'] + $t['perempuan'] + $t['tanpa_jenis_kelamin']], $titik),
                'laki_laki' => $laki,
                'perempuan' => $perempuan,
                'tanpa_jenis_kelamin' => $tanpa,
                'jumlah' => $laki + $perempuan + $tanpa,
            ];
        }

        $total = fn (array $baris) => [
            'laki_laki' => array_sum(array_column($baris, 'laki_laki')),
            'perempuan' => array_sum(array_column($baris, 'perempuan')),
            'tanpa_jenis_kelamin' => array_sum(array_column($baris, 'tanpa_jenis_kelamin')),
            'jumlah' => array_sum(array_column($baris, 'jumlah')),
        ];

        if ($rincian['belum_terklasifikasi'] > 0) {
            $peringatan[] = ['kode' => 'penerima_belum_terklasifikasi', 'pesan' => $rincian['belum_terklasifikasi'].' penerima aktif belum terklasifikasi (jenjang/kelompok belum lengkap) dan tidak masuk baris mana pun.'];
        }

        return [
            'peserta_didik' => ['baris' => $blok['peserta_didik'], 'total' => $total($blok['peserta_didik'])],
            'non_peserta_didik' => ['baris' => $blok['non_peserta_didik'], 'total' => $total($blok['non_peserta_didik'])],
            'belum_terklasifikasi' => $rincian['belum_terklasifikasi'],
        ];
    }

    /**
     * Baris biaya operasional per sub-kategori pengeluaran.
     *
     * @param  array<string, mixed>  $realisasi
     * @return list<array<string, mixed>>
     */
    private function barisOperasional(array $realisasi): array
    {
        $baris = [];

        foreach (SubKategoriPengeluaran::cases() as $sub) {
            $baris[] = [
                'sub_kategori' => $sub->value,
                'label' => $sub->label(),
                'biaya_per_hari' => $realisasi['per_sub'][$sub->value]['jumlah'],
                'keterangan' => $realisasi['per_sub'][$sub->value]['keterangan'] === [] ? null : 'Kategori lama: '.implode(', ', $realisasi['per_sub'][$sub->value]['keterangan']),
            ];
        }

        return $baris;
    }
}
