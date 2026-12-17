<?php

namespace App\Services\LaporanBgn\Pdf;

/** Halaman lampiran bukti foto nota. */
final class HalamanBuktiPdf
{
    public function __construct(private readonly LaporanPdf $pdf) {}

    public function tampil(iterable $bukti, int $dilewati): void
    {
        $i = 0;

        foreach ($bukti as $b) {
            if ($i % 2 === 0) {
                $this->pdf->halaman();

                if ($i === 0) {
                    $this->kepalaLampiran();
                }
            }

            $i = $this->buktiSatu($b, $i);
        }

        if ($dilewati > 0 && $i > 0) {
            $this->pdf->SetFont('Helvetica', 'I', 8);
            $this->pdf->SetX($this->pdf->margin);
            $this->pdf->MultiCell(0, 4, Teks::tetap("{$dilewati} bukti lain tidak disertakan (batas ".(int) config('laporan-bgn.maks_bukti', 20).' foto per berkas).'), 0, 'L');
        }
    }

    private function gambar(string $jpeg, KotakGambar $kotak): bool
    {
        $info = @getimagesizefromstring($jpeg);

        if ($info === false || ($info[2] ?? 0) !== IMAGETYPE_JPEG || $info[0] < 1 || $info[1] < 1) {
            return false;
        }

        $skala = min($kotak->lebar / $info[0], $kotak->tinggi / $info[1]);
        $w = $info[0] * $skala;
        $h = $info[1] * $skala;
        $dir = dirname($this->tempDasar());
        $berkas = tempnam(is_dir($dir) ? $dir : sys_get_temp_dir(), 'bkt');

        if ($berkas === false) {
            return false;
        }

        try {
            file_put_contents($berkas, $jpeg);
            $this->pdf->Image($berkas, $this->pdf->margin + ($kotak->lebar - $w) / 2, $kotak->y, $w, $h, 'JPG');
        } finally {
            @unlink($berkas);
        }

        return true;
    }

    private function tempDasar(): string
    {
        return rtrim(storage_path((string) config('laporan-bgn.direktori_kerja', 'app/private/laporan-bgn-tmp')), '/\\').DIRECTORY_SEPARATOR.'x';
    }

    private function kepalaLampiran(): void
    {
                $this->pdf->SetFont('Helvetica', 'B', 11);
                $this->pdf->Cell(0, 6, 'LAMPIRAN BUKTI', 0, 1, 'C');
                $this->pdf->SetFont('Helvetica', 'I', 7.5);
                $this->pdf->MultiCell(0, 3.8, Teks::tetap('Foto nota/bukti di bawah dilampirkan terpisah dari format laporan BGN; diperkecil untuk keperluan cetak.'), 0, 'C');
                $this->pdf->Ln(2);
    }

    /** Satu foto bukti beserta labelnya; mengembalikan nomor bukti berikutnya. */
    private function buktiSatu(array $b, int $i): int
    {
        $w = $this->pdf->lebarIsi();
        $tinggiKotak = 132.0;

        $i++;
        $y = $this->pdf->GetY();
        $this->pdf->SetFont('Helvetica', 'B', 9);
        $this->pdf->SetXY($this->pdf->margin, $y);
        $this->pdf->MultiCell(0, 4.5, Teks::bersih('Bukti '.$i.': '.$b['label'], 160), 0, 'L');
        $y = $this->pdf->GetY() + 1;

        if ($b['jpeg'] === null || ! $this->gambar((string) $b['jpeg'], new KotakGambar($y, $w, $tinggiKotak))) {
            $this->pdf->SetFont('Helvetica', 'I', 8);
            $this->pdf->SetXY($this->pdf->margin, $y);
            $this->pdf->Cell(0, 5, '(foto bukti tidak dapat ditampilkan)', 0, 1);
            $this->pdf->SetY($y + 8);
        } else {
            $this->pdf->SetY($y + $tinggiKotak + 4);
        }
        return $i;
    }
}
