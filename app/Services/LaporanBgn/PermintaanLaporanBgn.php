<?php

namespace App\Services\LaporanBgn;

use App\Enums\JenisLaporanBgn;
use App\Models\LaporanBgn;
use App\Models\Sppg;
use App\Models\User;

/** Permintaan satu laporan BGN: jenis lampiran, SPPG, dan periode. */
final class PermintaanLaporanBgn
{
    public readonly JenisLaporanBgn $jenis;

    public readonly Sppg $sppg;

    public readonly PeriodeLaporan $periode;

    public function __construct(JenisLaporanBgn $jenis, Sppg $sppg, PeriodeLaporan $periode)
    {
        $this->jenis = $jenis;
        $this->sppg = $sppg;
        $this->periode = $periode;
    }

    public function konteks(bool $samarkan): KonteksLaporanBgn
    {
        return new KonteksLaporanBgn($this->sppg, $this->periode, $samarkan);
    }

    public function awalTeks(): string
    {
        return $this->periode->awal->toDateString();
    }

    public function akhirTeks(): string
    {
        return $this->periode->akhir->toDateString();
    }

    /** Nomor LPA yang sudah pernah diterbitkan untuk permintaan ini, bila jenisnya bernomor. */
    public function nomorTersimpan(PenomoranLaporanService $penomoran): ?LaporanBgn
    {
        return $this->jenis->bernomor()
            ? $penomoran->baca($this->sppg, $this->jenis, $this->periode->awal, $this->periode->akhir)
            : null;
    }

    /**
     * Kepala keluaran laporan: jenis, lampiran, judul, dan periode.
     *
     * @return array<string, mixed>
     */
    public function kepala(): array
    {
        return [
            'jenis' => $this->jenis->value,
            'lampiran' => $this->jenis->lampiran(),
            'judul' => $this->jenis->judul(),
            'periode' => $this->periodeTampil((int) $this->periode->akhir->format('Y')),
        ];
    }

    /** @return array{awal: string, akhir: string, tahun: int} */
    public function periodeTampil(int $tahun): array
    {
        return ['awal' => $this->awalTeks(), 'akhir' => $this->akhirTeks(), 'tahun' => $tahun];
    }

    /**
     * Nilai audit akses laporan (tanpa isi data).
     *
     * @return array<string, mixed>
     */
    /**
     * Terbitkan nomor LPA permintaan ini (idempoten).
     *
     * @return array{0: LaporanBgn, 1: bool} catatan nomor dan apakah baru diterbitkan
     */
    public function terbitkanNomor(PenomoranLaporanService $penomoran, User $pengguna): array
    {
        return $penomoran->terbitkan($this->sppg, $this->jenis, $this->periode, (int) $pengguna->getKey());
    }

    /**
     * Nilai audit nomor terbit (tanpa isi data laporan).
     *
     * @return array<string, mixed>
     */
    public function nilaiAuditTerbit(LaporanBgn $catatan): array
    {
        return [
            'jenis' => $catatan->jenis,
            'periode_awal' => $this->awalTeks(),
            'periode_akhir' => $this->akhirTeks(),
            'nomor' => $catatan->nomor,
        ];
    }

    /** @return array<string, mixed> */
    public function hasilTerbit(LaporanBgn $catatan, bool $baru): array
    {
        return [
            'jenis' => $catatan->jenis,
            'periode' => $this->periodeTampil((int) $catatan->tahun),
            'nomor' => $catatan->nomor,
            'nomor_urut' => $catatan->nomor_urut,
            'baru' => $baru,
        ];
    }

    public function nilaiAuditAkses(?string $nomor): array
    {
        return [
            'jenis' => $this->jenis->value,
            'lampiran' => $this->jenis->lampiran(),
            'periode_awal' => $this->awalTeks(),
            'periode_akhir' => $this->akhirTeks(),
            'nomor' => $nomor,
        ];
    }
}
