<?php

namespace App\Services\LaporanBgn\Pdf;

/** Isi render PDF: data laporan dan foto bukti. */
final class IsiRenderPdf
{
    /**
     * @param  array<string, mixed>  $laporan  keluaran LaporanBgnService::susun()
     * @param  iterable<array{label: string, jpeg: string|null}>  $bukti  foto nota (JPEG sudah diperkecil), dibaca satu per satu
     */
    public function __construct(
        public readonly array $laporan,
        public readonly iterable $bukti,
    ) {}
}
