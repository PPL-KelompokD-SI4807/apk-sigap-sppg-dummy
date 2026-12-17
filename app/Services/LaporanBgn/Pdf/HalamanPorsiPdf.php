<?php

namespace App\Services\LaporanBgn\Pdf;

/** Halaman Lampiran 30a (porsi). */
final class HalamanPorsiPdf extends HalamanLaporanPdf
{
    public function tampil(): void
    {
        $sppg = (array) $this->d['sppg'];
        $this->kop('REKAPITULASI PERHITUNGAN PORSI MBG di SPPG', null, 12);
        $this->kv('Periode', Teks::tanggalPanjang($this->d['periode']['awal']).' - '.Teks::tanggalPanjang($this->d['periode']['akhir']), new TataKv(0, 28));
        $this->kv('Nama SPPG', Teks::bersih($sppg['nama'] ?? '', 100), new TataKv(0, 28));
        $this->pdf->Ln(2);

        $penanda = (string) ($this->d['penyamaran']['penanda'] ?? '<5');

        foreach ((array) $this->d['tabel'] as $t) {
            $this->pekan($t, $penanda);
        }

        $this->catatanAkhir($penanda);
        $this->catatanSistem();
        (new TandaTanganPdf($this->pdf, $this->d))->tampil();
    }

    /** Satu tabel pekan Lampiran 30a. */
    private function pekan(array $t, string $penanda): void
    {
        $n = max(1, count($t['hari']));
        $tetap = 7 + 50 + 17 + 38;
        $perHari = ($this->pdf->lebarIsi() - $tetap) / $n;
        $wPorsi = round($perHari * 0.4, 2);
        $wBiaya = round($perHari - $wPorsi, 2);
        $lebar = [7.0, 50.0, 17.0];
        $rata = ['C', 'L', 'R'];
        $baris1 = [['t' => 'No', 'rowspan' => 2], ['t' => 'KEBUTUHAN', 'rowspan' => 2], ['t' => 'ANGGARAN', 'rowspan' => 2]];
        $baris2 = [];

        foreach ($t['hari'] as $h) {
            $lebar[] = $wPorsi;
            $lebar[] = $wBiaya;
            array_push($rata, 'R', 'R');
            $baris1[] = ['t' => Teks::tetap(Teks::tanggalPanjang($h['tanggal'])), 'span' => 2];
            array_push($baris2, ['t' => 'JUMLAH PORSI'], ['t' => 'BIAYA PER HARI']);
        }

        array_push($lebar, 14.0, 24.0);
        array_push($rata, 'R', 'R');
        $baris1[] = ['t' => 'TOTAL', 'span' => 2];
        array_push($baris2, ['t' => 'PORSI'], ['t' => 'BIAYA']);

        $this->pdf->SetX($this->pdf->margin);
        $this->pdf->butuhRuang((count($t['baris']) + 1) * 4.6 + 22);
        $this->pdf->SetFont('Helvetica', 'B', 8);
        $this->pdf->Cell(0, 4.5, Teks::tetap('Pekan mulai '.Teks::tanggalPanjang($t['pekan_mulai'])), 0, 1);
        $tabel = new TabelPdf($this->pdf, $lebar, $rata, ['ukuran' => 7, 'tinggiBaris' => 3.8, 'pad' => 0.8]);
        $tabel->kepala([$baris1, $baris2]);
        $no = 0;
        $nilai = fn (mixed $v, bool $uang = false): string => $v === null ? $penanda : Teks::angka($v);

        foreach ($t['baris'] as $b) {
            $no++;
            $sel = [(string) $no, Teks::bersih($b['label'], 60).($b['estimasi'] ? ' *' : ''), $b['anggaran_per_porsi'] === null ? '-' : Teks::angka($b['anggaran_per_porsi'])];

            foreach ($b['per_hari'] as $h) {
                $sel[] = $nilai($h['porsi']);
                $sel[] = $nilai($h['biaya']);
            }

            $sel[] = $nilai($b['total_porsi']);
            $sel[] = $nilai($b['total_biaya']);
            $tabel->baris($sel);
        }

        $total = [['t' => 'Total', 'span' => 3, 'rata' => 'L']];

        foreach ($t['total']['per_hari'] as $h) {
            $total[] = $nilai($h['porsi']);
            $total[] = $nilai($h['biaya']);
        }

        $total[] = $nilai($t['total']['total_porsi']);
        $total[] = $nilai($t['total']['total_biaya']);
        $tabel->baris($total, true, true);
        $this->pdf->Ln(4);
    }

    private function catatanAkhir(string $penanda): void
    {
        $this->pdf->SetX($this->pdf->margin);
        $this->pdf->teksBaris(Teks::tetap('Total periode: '.Teks::angka($this->d['total_periode']['porsi']).' porsi, biaya bahan baku acuan '.Teks::rupiah($this->d['total_periode']['biaya']).'.'), ['tinggi' => 4.2, 'gaya' => 'B', 'ukuran' => 8]);
        $this->pdf->teksBaris(Teks::tetap('* '.(string) $this->d['catatan_estimasi']), ['tinggi' => 3.8, 'gaya' => 'I', 'ukuran' => 7]);

        if (($this->d['penyamaran']['diterapkan'] ?? false) === true) {
            $this->pdf->teksBaris(Teks::tetap('Kelompok dengan penerima kurang dari '.(int) $this->d['penyamaran']['ambang_k'].' digabung/tersamar demi privasi (tanda "'.$penanda.'").'), ['tinggi' => 3.8, 'gaya' => 'I', 'ukuran' => 7]);
        }

        $this->pdf->Ln(2);
    }
}
