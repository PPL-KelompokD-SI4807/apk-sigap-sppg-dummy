<?php

namespace App\Services\LaporanBgn\Pdf;

/** Halaman Lampiran 30b (harian). */
final class HalamanHarianPdf extends HalamanLaporanPdf
{
    public function tampil(): void
    {
        $sppg = (array) $this->d['sppg'];
        $this->kop('LAPORAN HARIAN PENGGUNAAN DANA PROGRAM MBG TA '.substr((string) $this->d['tanggal'], 0, 4), null, 12);
        $this->kv('Nomor', $this->nomor(), new TataKv(0, 30));
        $this->kv('Nama SPPG', Teks::bersih($sppg['nama'] ?? '', 100), new TataKv(0, 30));
        $this->kv('Kecamatan', Teks::bersih($sppg['kecamatan'] ?? '', 100), new TataKv(0, 30));
        $this->kv('Kab/Kota', Teks::bersih($sppg['kab_kota'] ?? '', 100), new TataKv(0, 30));
        $this->kv('Provinsi', Teks::bersih($sppg['provinsi'] ?? '', 100), new TataKv(0, 30));
        $this->kv('Tanggal', Teks::tanggalPanjang($this->d['tanggal']), new TataKv(0, 30));
        $this->pdf->Ln(2);

        $s = (array) $this->d['sasaran_penerima_manfaat'];
        $this->judulBagian('Sasaran Penerima Manfaat');
        $this->sasaran('A. Peserta Didik', 'Nama Sekolah', (array) $s['peserta_didik']);
        $this->sasaran('B. Non-Peserta Didik', 'Nama Posyandu', (array) $s['non_peserta_didik']);

        $this->catatanTanpaJenisKelamin($s);

        $this->pdf->Ln(2);
        $this->rincianPembelanjaan();
        $this->catatanSistem();
        (new TandaTanganPdf($this->pdf, $this->d))->tampil();
    }

    private function sasaran(string $judul, string $kolomNama, array $blok): void
    {
        $this->subJudul($judul);
        $tabel = new TabelPdf($this->pdf, [66.0, 52.0, 22.0, 22.0, 24.0], ['L', 'L', 'R', 'R', 'R']);
        $tabel->kepala([[
            ['t' => 'Kelompok Penerima Manfaat', 'rowspan' => 2], ['t' => $kolomNama, 'rowspan' => 2], ['t' => 'Jenis Kelamin', 'span' => 2], ['t' => 'Jumlah', 'rowspan' => 2],
        ], [['t' => 'Jml Laki-laki'], ['t' => 'Jml Perempuan']]]);

        foreach ($blok['baris'] as $b) {
            if ($b['rincian'] === []) {
                $tabel->baris([Teks::bersih($b['label'], 80), '-', '0', '0', '0']);

                continue;
            }

            foreach ($b['rincian'] as $i => $t) {
                $tabel->baris([$i === array_key_first($b['rincian']) ? Teks::bersih($b['label'], 80) : '', Teks::bersih($t['nama'], 60), Teks::angka($t['laki_laki']), Teks::angka($t['perempuan']), Teks::angka($t['jumlah'])]);
            }
        }

        $t = (array) $blok['total'];
        $tabel->baris([['t' => 'Total', 'span' => 2, 'rata' => 'L'], Teks::angka($t['laki_laki']), Teks::angka($t['perempuan']), Teks::angka($t['jumlah'])], true, true);
        $this->pdf->Ln(3);
    }

    /** @param array<string, mixed> $s sasaran penerima manfaat */
    private function catatanTanpaJenisKelamin(array $s): void
    {
        $tanpa = 0;

        foreach (['peserta_didik', 'non_peserta_didik'] as $blok) {
            foreach ($s[$blok]['baris'] as $b) {
                $tanpa += (int) $b['tanpa_jenis_kelamin'];
            }
        }

        if ($tanpa > 0) {
            $this->pdf->teksBaris(Teks::tetap("Catatan: Jumlah mencakup {$tanpa} penerima yang jenis kelaminnya belum tercatat."), ['tinggi' => 3.8, 'gaya' => 'I', 'ukuran' => 7]);
        }

    }

    private function rincianPembelanjaan(): void
    {
        $r = (array) $this->d['rincian_pembelanjaan'];
        $this->judulBagian('Rincian Pembelanjaan');

        $this->bahanBaku($r);

        $this->operasional($r);

        $this->insentif($r);
    }

    /** @param array<string, mixed> $r rincian pembelanjaan */
    private function bahanBaku(array $r): void
    {
        $this->subJudul('A. Bahan Baku Pangan');
        $bb = (array) $r['bahan_baku_pangan'];
        $tabel = new TabelPdf($this->pdf, [70.0, 24.0, 22.0, 32.0, 38.0], ['L', 'R', 'L', 'R', 'R']);
        $tabel->kepala([[['t' => 'Nama Bahan Baku'], ['t' => 'Jumlah'], ['t' => 'Unit Satuan'], ['t' => 'Harga Satuan'], ['t' => 'Total']]]);

        foreach ($bb['rincian'] as $b) {
            $tabel->baris([Teks::bersih($b['nama'], 60), Teks::desimal((string) $b['jumlah']), Teks::bersih($b['satuan'], 20), Teks::angka($b['harga_satuan']), Teks::angka($b['total'])]);
        }

        if ((int) $bb['bahan_baku_lainnya'] !== 0) {
            $tabel->baris([Teks::tetap('Bahan baku lainnya (tanpa rincian pembelian)'), '-', '-', '-', Teks::angka($bb['bahan_baku_lainnya'])]);
        }

        $tabel->baris([['t' => 'Total Belanja Bahan Baku Pangan', 'span' => 4, 'rata' => 'L'], Teks::angka($bb['total'])], true, true);
        $this->pdf->Ln(3);

    }

    /** @param array<string, mixed> $r rincian pembelanjaan */
    private function operasional(array $r): void
    {
        $this->subJudul('B. Biaya Operasional');
        $ops = (array) $r['biaya_operasional'];
        $tabel = new TabelPdf($this->pdf, [78.0, 40.0, 68.0], ['L', 'R', 'L']);
        $tabel->kepala([[['t' => 'Kebutuhan'], ['t' => 'Biaya per Hari (Rp)'], ['t' => 'Keterangan']]]);

        foreach ($ops['baris'] as $b) {
            $tabel->baris([Teks::bersih($b['label'], 80), Teks::angka($b['biaya_per_hari']), Teks::bersih($b['keterangan'] ?? '', 100)]);
        }

        $tabel->baris([['t' => 'Total Biaya Operasional', 'rata' => 'L'], Teks::angka($ops['total']), ''], true, true);
        $this->pdf->Ln(3);

    }

    /** @param array<string, mixed> $r rincian pembelanjaan */
    private function insentif(array $r): void
    {
        $this->subJudul('C. Biaya Insentif Fasilitas SPPG');
        $ins = (array) $r['insentif_fasilitas'];
        $tabel = new TabelPdf($this->pdf, [78.0, 40.0, 68.0], ['L', 'R', 'L']);
        $tabel->kepala([[['t' => 'Uraian'], ['t' => 'Jumlah'], ['t' => 'Keterangan']]]);
        $tabel->baris([Teks::tetap('Biaya Insentif Fasilitas SPPG'), Teks::angka($ins['jumlah']), Teks::bersih($ins['keterangan'] ?? '', 100)]);
        $this->pdf->Ln(1);
        $this->pdf->teksBaris(Teks::tetap('Total belanja hari ini: '.Teks::rupiah($r['total_belanja']).'.'), ['tinggi' => 4.2, 'gaya' => 'B', 'ukuran' => 8]);
        $this->pdf->Ln(2);
    }
}
