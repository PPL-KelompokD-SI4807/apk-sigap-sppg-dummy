<?php

namespace App\Services\LaporanBgn\Pdf;

/** Halaman Lampiran 30d-B (anggaran). */
final class HalamanAnggaranPdf extends HalamanLaporanPdf
{
    public function tampil(): void
    {
        $periode = (array) $this->d['periode'];
        $this->kop('LAPORAN BULANAN PENGGUNAAN DANA PROGRAM MBG TA '.(int) $periode['tahun'], 'B. Laporan Bulanan (Anggaran)', 11);
        $this->kv('Nomor', $this->nomor(), new TataKv(0, 30));
        $this->kv('Periode', 'Bulan '.Teks::bulanTahun($periode['awal']), new TataKv(0, 30));
        $this->pdf->Ln(2);

        $tabel = new TabelPdf($this->pdf, [9.0, 20.0, 52.0, 24.0, 24.0, 25.0, 32.0], ['C', 'C', 'L', 'R', 'R', 'R', 'L'], ['ukuran' => 8, 'tinggiBaris' => 4]);
        $tabel->kepala([[['t' => 'No'], ['t' => 'Tanggal'], ['t' => 'Perihal'], ['t' => 'Dana Masuk'], ['t' => 'Dana Keluar'], ['t' => 'Saldo'], ['t' => 'Keterangan']]]);

        foreach ((array) $this->d['baris'] as $b) {
            $this->barisAnggaran($tabel, $b);
        }

        $t = (array) $this->d['total'];
        $tabel->baris([['t' => 'Total', 'span' => 3, 'rata' => 'L'], Teks::angka($t['dana_masuk']), Teks::angka($t['dana_keluar']), Teks::angka($t['saldo_akhir']), ''], true, true);
        $this->pdf->Ln(2);
        $this->pdf->teksBaris(Teks::bersih($this->d['catatan_kaki'] ?? ''), ['tinggi' => 4, 'gaya' => 'I', 'ukuran' => 7.5]);
        $this->pdf->Ln(2);
        $this->catatanSistem();
        (new TandaTanganPdf($this->pdf, $this->d))->tampil();
    }

    /** Satu baris tabel anggaran (judul, subkelompok, atau data). */
    private function barisAnggaran(TabelPdf $tabel, array $b): void
    {
        $tipe = $b['tipe'];

        if ($tipe === 'judul') {
            $tabel->baris(['', '', Teks::bersih($b['perihal']), '', '', '', ''], true);

            return;
        }

        if ($tipe === 'subkelompok') {
            $tabel->baris(['', '', '  '.Teks::bersih($b['perihal']), '', '', '', 'Subtotal '.Teks::angka($b['subtotal'] ?? 0)], true);

            return;
        }

        $tabel->baris([
            $b['no'] === null ? '' : (string) $b['no'],
            Teks::tanggalPendek($b['tanggal']),
            Teks::bersih($b['perihal'], (int) config('laporan-bgn.maks_teks_sel', 80)),
            $b['dana_masuk'] === null ? '' : Teks::angka($b['dana_masuk']),
            $b['dana_keluar'] === null ? '' : Teks::angka($b['dana_keluar']),
            $b['saldo'] === null ? '' : Teks::angka($b['saldo']),
            Teks::bersih($b['keterangan'] ?? '', (int) config('laporan-bgn.maks_teks_sel', 80)),
        ]);
    }
}
