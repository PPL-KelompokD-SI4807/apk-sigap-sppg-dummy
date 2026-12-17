<?php

namespace App\Services\LaporanBgn\Pdf;

/** Tujuan render PDF: berkas keluaran dan opsi render. */
final class TujuanRenderPdf
{
    /** @param array{bukti_dilewati?: int} $opsi */
    public function __construct(
        public readonly string $tujuan,
        public readonly array $opsi = [],
    ) {}
}
