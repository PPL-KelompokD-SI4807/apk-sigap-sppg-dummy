<?php

namespace App\Services\LaporanBgn\Pdf;

/** Halaman Lampiran 30c/30d-A (ringkasan). */
final class HalamanRingkasanPdf extends HalamanLaporanPdf
{
    public function tampil(bool $bulanan): void
    {
        $periode = (array) $this->d['periode'];
        $tahun = (int) $periode['tahun'];

        if ($bulanan) {
            $this->kop('LAPORAN BULANAN PENGGUNAAN DANA PROGRAM MBG TA '.$tahun, 'A. Laporan Bulanan (Summary)', 11);
        } else {
            $this->kop('LAPORAN 2 (DUA) MINGGUAN PENGGUNAAN DANA PROGRAM MBG TA '.$tahun, null, 11);
        }

        $this->kv('Nomor', $this->nomor(), new TataKv(0, 30));
        $this->kv('Periode', $bulanan ? 'Bulan '.Teks::bulanTahun($periode['awal']) : Teks::tanggalPendek($periode['awal']).' s/d '.Teks::tanggalPendek($periode['akhir']), new TataKv(0, 30));
        $this->pdf->Ln(3);

        $this->pelapor();
        $this->pdf->Ln(3);
        $this->pdf->teksBaris('Dengan ini menyampaikan laporan penggunaan dana sebagai berikut:', ['tinggi' => 5, 'gaya' => '', 'ukuran' => 9.5]);
        $this->pdf->Ln(1);

        $this->rincianKeuangan();

        $this->keterangan();
        $this->catatanSistem();
        (new TandaTanganPdf($this->pdf, $this->d))->tampil();
    }

    private function pelapor(): void
    {
        $p = (array) $this->d['pelapor'];
        $this->pdf->teksBaris('Yang bertandatangan di bawah ini:', ['tinggi' => 5, 'gaya' => '', 'ukuran' => 9.5]);
        $this->pdf->Ln(1);

        foreach ([['Nama', $p['nama'] ?? null], ['Jabatan', $p['jabatan'] ?? null], ['Yayasan', $p['yayasan'] ?? null], ['SPPG', $p['sppg'] ?? null], ['ID SPPG', $p['id_sppg'] ?? null],
            ['Kecamatan', $p['kecamatan'] ?? null], ['Kab/Kota', $p['kab_kota'] ?? null], ['Provinsi', $p['provinsi'] ?? null]] as [$label, $nilai]) {
            $this->kv($label, $this->atau($nilai, $label === 'Nama' ? '(Nama Lengkap)' : '-'), new TataKv(6, 30));
        }

    }

    private function rincianKeuangan(): void
    {
        $k = (array) $this->d['rincian_keuangan'];
        $r = (array) $k['realisasi_anggaran'];
        $this->pdf->teksBaris('I. Rincian Keuangan', ['tinggi' => 5, 'gaya' => 'B', 'ukuran' => 9.5]);
        $this->kv('Saldo Awal Periode', Teks::rupiah($k['saldo_awal']), new TataKv(6, 62));
        $this->kv('Dana Pemasukan - Total', Teks::rupiah($k['dana_pemasukan_total']), new TataKv(6, 62));
        $this->pdf->SetX($this->pdf->margin + 6);
        $this->pdf->teksBaris('Realisasi Anggaran', ['tinggi' => 5, 'gaya' => '', 'ukuran' => 9.5]);
        $this->kv('Bahan Baku', Teks::rupiah($r['bahan_baku']), new TataKv(12, 56));
        $this->kv('Operasional', Teks::rupiah($r['operasional']), new TataKv(12, 56));
        $this->kv('Insentif Fasilitas SPPG', Teks::rupiah($r['insentif_fasilitas']), new TataKv(12, 56));
        $this->kv('Total', Teks::rupiah($r['total']), new TataKv(12, 56));
        $this->kv('Sisa Anggaran - Total', Teks::rupiah($k['sisa_anggaran_total']), new TataKv(6, 62));
        $this->pdf->Ln(3);

    }

    private function keterangan(): void
    {
        $ket = (array) $this->d['keterangan'];
        $this->pdf->teksBaris('II. Keterangan', ['tinggi' => 5, 'gaya' => 'B', 'ukuran' => 9.5]);
        $this->pdf->SetX($this->pdf->margin + 6);
        $this->pdf->SetFont('Helvetica', '', 9.5);
        $this->pdf->MultiCell(0, 4.8, Teks::bersih($ket['kalimat_pembuka'] ?? ''), 0, 'L');
        $this->kv('Bahan Baku', Teks::bersih($ket['bahan_baku'] ?? '', 400), new TataKv(6, 56));
        $this->kv('Operasional', Teks::bersih($ket['operasional'] ?? '', 600), new TataKv(6, 56));
        $this->kv('Insentif Fasilitas SPPG', Teks::bersih($ket['insentif_fasilitas'] ?? '', 400), new TataKv(6, 56));
        $this->kv('No. Rekening / Virtual Account', $this->atau($ket['no_rekening_va'] ?? null, '-'), new TataKv(6, 56));
        $this->pdf->Ln(3);
        $this->pdf->SetX($this->pdf->margin);
        $this->pdf->SetFont('Helvetica', '', 9.5);
        $this->pdf->MultiCell(0, 4.8, Teks::bersih($ket['sisa_dana_dialihkan'] ?? ''), 0, 'J');
        $this->pdf->Ln(3);
    }
}
