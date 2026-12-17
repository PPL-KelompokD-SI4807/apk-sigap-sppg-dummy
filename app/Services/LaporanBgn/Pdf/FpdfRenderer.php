<?php

namespace App\Services\LaporanBgn\Pdf;

use RuntimeException;

/**
 * Render PDF Lampiran 30a-30d dengan setasign/fpdf (R07-3). Folio (config laporan-bgn.kertas_mm), font inti.
 * Halaman format BGN dan halaman lampiran bukti (foto nota) terpisah. Hanya angka agregat dan teks yang sudah
 * ada di keluaran LaporanBgnService::susun(); tidak ada kueri basis data di sini.
 */
final class FpdfRenderer implements PdfRenderer
{
    public function render(IsiRenderPdf $isi, TujuanRenderPdf $tujuan): void
    {
        $laporan = $isi->laporan;
        $jenis = (string) ($laporan['jenis'] ?? '');
        $lanskap = $jenis === 'porsi' || ($jenis === 'bulanan_penerima' && (bool) config('laporan-bgn.penerima_lanskap'));
        $pdf = new LaporanPdf($lanskap ? 'L' : 'P', $this->kertas(), $lanskap ? 10.0 : 12.0);
        $pdf->judulLampiran((string) ($laporan['lampiran'] ?? ''));
        $pdf->halaman();

        $this->halaman($pdf, $isi, $lanskap);
        (new HalamanBuktiPdf($pdf))->tampil($isi->bukti, (int) ($tujuan->opsi['bukti_dilewati'] ?? 0));
        $pdf->Output('F', $tujuan->tujuan);
    }

    private function halaman(LaporanPdf $pdf, IsiRenderPdf $isi, bool $lanskap): void
    {
        $laporan = $isi->laporan;

        match ((string) ($laporan['jenis'] ?? '')) {
            'porsi' => (new HalamanPorsiPdf($pdf, $laporan))->tampil(),
            'harian' => (new HalamanHarianPdf($pdf, $laporan))->tampil(),
            'dua_mingguan' => (new HalamanRingkasanPdf($pdf, $laporan))->tampil(false),
            'bulanan_ringkasan' => (new HalamanRingkasanPdf($pdf, $laporan))->tampil(true),
            'bulanan_anggaran' => (new HalamanAnggaranPdf($pdf, $laporan))->tampil(),
            'bulanan_penerima' => (new HalamanPenerimaPdf($pdf, $laporan))->tampil($lanskap),
            default => throw new RuntimeException('Jenis laporan tidak dikenal.'),
        };
    }

    /** @return array{0: float, 1: float} */
    private function kertas(): array
    {
        $k = (array) config('laporan-bgn.kertas_mm', [210.0, 330.0]);

        return [(float) ($k[0] ?? 210.0), (float) ($k[1] ?? 330.0)];
    }
}
