<?php

namespace App\Services\Keuangan;

use App\Enums\StatusPersetujuanPengeluaran;
use App\Models\Pengeluaran;
use BackedEnum;
use Carbon\CarbonInterface;

/** Pemeriksaan pengecualian sub_kategori pada ubah pengeluaran (ADR 2026-11-18). */
final class PemeriksaPerubahanPengeluaran
{
    /**
     * True bila pengeluaran tersimpan berstatus `disetujui` dan satu-satunya atribut yang BENAR-BENAR berubah
     * (nilai lama != baru, setelah normalisasi enum/tanggal/rupiah) adalah `sub_kategori`. Atribut yang hanya
     * "kotor" tetapi bernilai sama dikembalikan ke nilai asal agar tidak masuk audit.
     */
    public function hanyaSubKategoriBerubah(Pengeluaran $pengeluaran): bool
    {
        if ($pengeluaran->status_persetujuan !== StatusPersetujuanPengeluaran::Disetujui) {
            return false;
        }

        $berubah = [];
        $sama = [];

        foreach (array_keys($pengeluaran->getDirty()) as $kolom) {
            if ($this->normalisasi($kolom, $pengeluaran->getOriginal($kolom)) === $this->normalisasi($kolom, $pengeluaran->getAttribute($kolom))) {
                $sama[] = $kolom;
            } else {
                $berubah[] = $kolom;
            }
        }

        if ($berubah !== ['sub_kategori']) {
            return false;
        }

        $pengeluaran->syncOriginalAttributes($sama);

        return true;
    }

    private function normalisasi(string $kolom, mixed $nilai): ?string
    {
        return match (true) {
            $nilai === null || $nilai === '' => null,
            $nilai instanceof BackedEnum => (string) $nilai->value,
            $nilai instanceof CarbonInterface => $nilai->format('Y-m-d'),
            $kolom === 'nominal' => (string) Rupiah::bulat($nilai),
            default => (string) $nilai,
        };
    }
}
