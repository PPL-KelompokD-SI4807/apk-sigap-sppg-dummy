<?php

namespace App\Services\LaporanBgn\Pdf;

/**
 * Antarmuka render PDF laporan BGN (R07-3). Implementasi saat ini: FpdfRenderer (setasign/fpdf).
 * Pustaka dapat diganti tanpa mengubah agregator LaporanBgnService maupun job pengirim.
 */
interface PdfRenderer
{
    /** Tulis PDF satu laporan ke berkas tujuan. */
    public function render(IsiRenderPdf $isi, TujuanRenderPdf $tujuan): void;
}
