<?php

namespace App\Services\LaporanBgn\Pdf;

/** Bagian bersama halaman laporan BGN: kop, baris label-nilai, catatan sistem. */
abstract class HalamanLaporanPdf
{
    /** @param array<string, mixed> $d keluaran LaporanBgnService::susun() */
    public function __construct(
        protected readonly LaporanPdf $pdf,
        protected readonly array $d,
    ) {}

    protected function kop(string $judul, ?string $sub, float $ukuran): void
    {
        $this->pdf->SetFont('Helvetica', 'B', $ukuran);
        $this->pdf->MultiCell(0, $ukuran * 0.5, Teks::tetap($judul), 0, 'C');

        if ($sub !== null) {
            $this->pdf->SetFont('Helvetica', 'B', $ukuran - 1);
            $this->pdf->MultiCell(0, 5, Teks::tetap($sub), 0, 'C');
        }

        $this->pdf->Ln(3);
    }

    protected function kv(string $label, string $nilai, TataKv $tata): void
    {
        $this->pdf->SetFont('Helvetica', '', 9.5);
        $this->pdf->butuhRuang(6);
        $this->pdf->SetX($this->pdf->margin + $tata->indent);
        $this->pdf->Cell($tata->lebarLabel, 4.8, Teks::tetap($label), 0, 0);
        $this->pdf->Cell(3, 4.8, ':', 0, 0);
        $this->pdf->MultiCell(0, 4.8, $nilai, 0, 'L');
    }

    protected function judulBagian(string $teks): void
    {
        $this->pdf->SetFont('Helvetica', 'B', 10);
        $this->pdf->Cell(0, 5.5, Teks::tetap($teks), 0, 1);
    }

    protected function subJudul(string $teks): void
    {
        $this->pdf->butuhRuang(20);
        $this->pdf->SetFont('Helvetica', 'B', 9);
        $this->pdf->SetX($this->pdf->margin);
        $this->pdf->Cell(0, 5, Teks::tetap($teks), 0, 1);
    }

    protected function nomor(): string
    {
        $n = $this->d['nomor'] ?? null;

        return $n === null || $n === '' ? '(belum diterbitkan)' : Teks::bersih($n, 60);
    }

    protected function namaSppgUntukJabatan(mixed $nama): string
    {
        return trim((string) preg_replace('/^SPPG\s+/i', '', Teks::bersih($nama, 60)));
    }

    protected function atau(mixed $nilai, string $cadangan): string
    {
        $s = Teks::bersih($nilai, 120);

        return $s === '' ? Teks::tetap($cadangan) : $s;
    }

    protected function catatanSistem(): void
    {
        $daftar = (array) ($this->d['peringatan'] ?? []);

        if ($daftar === []) {
            return;
        }

        $this->pdf->SetX($this->pdf->margin);
        $this->pdf->SetFont('Helvetica', 'I', 7);
        $this->pdf->SetTextColor(120, 40, 40);

        foreach ($daftar as $p) {
            $this->pdf->SetX($this->pdf->margin);
            $this->pdf->MultiCell(0, 3.6, Teks::bersih('Catatan sistem: '.($p['pesan'] ?? ''), 220), 0, 'L');
        }

        $this->pdf->SetTextColor(0, 0, 0);
        $this->pdf->Ln(2);
    }

}
