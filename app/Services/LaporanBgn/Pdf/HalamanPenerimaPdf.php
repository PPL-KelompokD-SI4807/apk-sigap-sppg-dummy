<?php

namespace App\Services\LaporanBgn\Pdf;

/** Halaman Lampiran 30d-C (penerima). */
final class HalamanPenerimaPdf extends HalamanLaporanPdf
{
    private const KET = ['produksi' => 'Produksi', 'rencana_distribusi' => 'Rencana', 'tidak_ada_produksi' => '-'];

    public function tampil(bool $lanskap): void
    {
        $periode = (array) $this->d['periode'];
        $this->kop('LAPORAN BULANAN PENGGUNAAN DANA PROGRAM MBG TA '.(int) $periode['tahun'], 'C. Laporan Bulanan (Penerima Manfaat)', 11);
        $this->kv('Bulan', Teks::bulanTahun($periode['awal']), new TataKv(0, 30));
        $this->kv('Nama SPPG', Teks::bersih(((array) $this->d['sppg'])['nama'] ?? '', 100), new TataKv(0, 30));
        $this->pdf->Ln(2);

        [$tabel, $belum] = $this->tabelPenerima($lanskap);
        $this->barisHari($tabel, $belum);

        $this->barisTotal($tabel, $belum);
        $this->pdf->Ln(2);
        $this->pdf->SetX($this->pdf->margin);
        $this->pdf->teksBaris(Teks::tetap('* '.(string) $this->d['catatan_estimasi']), ['tinggi' => 3.8, 'gaya' => 'I', 'ukuran' => 7]);
        $this->pdf->Ln(1);
        $this->catatanSistem();
        (new TandaTanganPdf($this->pdf, $this->d))->tampil();
    }

    /** Tabel penerima beserta kepala dua baris; mengembalikan [tabel, ada kolom belum terklasifikasi]. */
    private function tabelPenerima(bool $lanskap): array
    {
        $kolom = (array) $this->d['kolom'];
        $peserta = (array) $kolom['peserta_didik'];
        $non = (array) $kolom['non_peserta_didik'];
        $belum = (int) $this->d['total_bulan']['belum_terklasifikasi'] > 0;
        $n = count($peserta) + count($non) + ($belum ? 1 : 0);
        $lebar = [5.0, 11.0, 15.0, 12.0];
        $rata = ['C', 'L', 'C', 'L'];
        $sisa = $this->pdf->lebarIsi() - array_sum($lebar) - 11.0;
        $w = round($sisa / $n, 2);

        for ($i = 0; $i < $n; $i++) {
            $lebar[] = $w;
            $rata[] = 'R';
        }

        $lebar[] = round($this->pdf->lebarIsi() - array_sum($lebar), 2);
        $rata[] = 'R';

        $baris1 = [['t' => 'No', 'rowspan' => 2], ['t' => 'Hari', 'rowspan' => 2], ['t' => 'Tanggal', 'rowspan' => 2], ['t' => 'Ket', 'rowspan' => 2],
            ['t' => 'Peserta Didik', 'span' => count($peserta)], ['t' => 'Non Peserta Didik', 'span' => count($non)]];

        if ($belum) {
            $baris1[] = ['t' => 'Belum terklasifikasi', 'rowspan' => 2];
        }

        $baris1[] = ['t' => 'Total', 'rowspan' => 2];
        $baris2 = array_map(fn (array $k) => ['t' => Teks::bersih($k['label'])], array_merge($peserta, $non));

        $tabel = new TabelPdf($this->pdf, $lebar, $rata, ['ukuran' => $lanskap ? 7.5 : 5.8, 'tinggiBaris' => $lanskap ? 4.2 : 3.3, 'pad' => $lanskap ? 1.0 : 0.6, 'ukuranKepala' => $lanskap ? 6.5 : 4.6]);
        $tabel->kepala([$baris1, $baris2]);

        return [$tabel, $belum];
    }

    private function barisHari(TabelPdf $tabel, bool $belum): void
    {
        $no = 0;

        foreach ((array) $this->d['hari'] as $h) {
            $sel = [(string) ++$no, Teks::tetap($h['hari']), Teks::tanggalPendek($h['tanggal']), Teks::tetap(self::KET[$h['ket']] ?? '-')];

            foreach (array_merge($h['peserta_didik'], $h['non_peserta_didik']) as $k) {
                $sel[] = Teks::angka($k['porsi']);
            }

            if ($belum) {
                $sel[] = Teks::angka($h['belum_terklasifikasi']);
            }

            $sel[] = Teks::angka($h['total']);
            $tabel->baris($sel);
        }

    }

    private function barisTotal(TabelPdf $tabel, bool $belum): void
    {
        $t = (array) $this->d['total_bulan'];
        $sel = [['t' => 'Total', 'span' => 4, 'rata' => 'L']];

        foreach (array_merge($t['peserta_didik'], $t['non_peserta_didik']) as $k) {
            $sel[] = Teks::angka($k['porsi']);
        }

        if ($belum) {
            $sel[] = Teks::angka($t['belum_terklasifikasi']);
        }

        $sel[] = Teks::angka($t['total']);
        $tabel->baris($sel, true, true);
    }
}
