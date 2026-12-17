<?php

namespace App\Services\LaporanBgn\Pdf;

/** Blok tanda tangan laporan BGN. */
final class TandaTanganPdf extends HalamanLaporanPdf
{
    /** Pihak Pertama (kiri), Pihak Kedua (kanan), Mengetahui (tengah bawah); blok tidak terbelah halaman. */
    public function tampil(): void
    {
        // Tinggi blok: tanggal + Pihak Pertama/Kedua + ruang tanda tangan + Mengetahui + ruang tanda tangan (~90 mm).
        $this->pdf->butuhRuang(92);
        $kolom = $this->pdf->lebarIsi() / 2;
        $y = $this->pdf->GetY() + 2;

        $this->barisTanggal($kolom, $y);
        $yNama = $this->pihakPertamaKedua($kolom, $y + 7);
        $this->mengetahui($kolom, $yNama);
    }

    private function barisTanggal(float $kolom, float $y): void
    {
        $p = (array) $this->d['penandatangan'];
        $kota = Teks::bersih($p['kota'] ?? '', 60);
        $tanggal = Teks::tanggalPanjang($p['tanggal'] ?? null);
        $this->baris(new KotakTeks($this->pdf->margin + $kolom, $y, $kolom), trim(($kota !== '' ? $kota : '(Kab/Kota)').', '.$tanggal));
    }

    /** Pihak Pertama dan Kedua beserta namanya; mengembalikan Y setelah nama. */
    private function pihakPertamaKedua(float $kolom, float $y): float
    {
        $p = (array) $this->d['penandatangan'];
        $sppg = (array) $this->d['sppg'];
        $m = $this->pdf->margin;
        $kiri = (array) $p['pihak_pertama'];
        $kanan = (array) $p['pihak_kedua'];

        $a = $this->baris(new KotakTeks($m, $y, $kolom), 'Pihak Pertama', 'B');
        $a = $this->baris(new KotakTeks($m, $a, $kolom), $this->atau($kiri['yayasan'] ?? null, '(Nama Yayasan)'));
        $b = $this->baris(new KotakTeks($m + $kolom, $y, $kolom), 'Pihak Kedua', 'B');
        $b = $this->baris(new KotakTeks($m + $kolom, $b, $kolom), Teks::tetap((string) ($kanan['jabatan'] ?? '')).' '.$this->namaSppgUntukJabatan($sppg['nama'] ?? ''));

        $yNama = max($a, $b) + 20;
        $a = $this->baris(new KotakTeks($m, $yNama, $kolom), $this->atau($kiri['nama'] ?? null, '(Nama Lengkap)'), 'B');
        $this->baris(new KotakTeks($m, $a, $kolom), Teks::tetap((string) ($kiri['jabatan'] ?? '')));
        $b = $this->baris(new KotakTeks($m + $kolom, $yNama, $kolom), $this->atau($kanan['nama'] ?? null, '(Nama Lengkap)'), 'B');

        return max($a, $b) + 8;
    }

    private function mengetahui(float $kolom, float $y): void
    {
        $p = (array) $this->d['penandatangan'];
        $sppg = (array) $this->d['sppg'];
        $tengah = (array) $p['mengetahui'];
        $x = $this->pdf->margin + $kolom / 2;

        $c = $this->baris(new KotakTeks($x, $y, $kolom), 'Mengetahui', 'B');
        $c = $this->baris(new KotakTeks($x, $c, $kolom), Teks::tetap((string) ($tengah['jabatan'] ?? '')).' '.$this->namaSppgUntukJabatan($sppg['nama'] ?? ''));
        $c = $this->baris(new KotakTeks($x, $c + 20, $kolom), $this->atau($tengah['nama'] ?? null, '(Nama Lengkap)'), 'B');
        $this->pdf->SetY($c + 2);
    }

    /** Satu baris teks rata tengah; mengembalikan Y setelahnya. */
    private function baris(KotakTeks $kotak, string $teks, string $gaya = ''): float
    {
        $this->pdf->SetFont('Helvetica', $gaya, 9);
        $this->pdf->SetXY($kotak->x, $kotak->y);
        $this->pdf->MultiCell($kotak->lebar, 4.5, $teks, 0, 'C');

        return $this->pdf->GetY();
    }
}
