<?php

namespace App\Services\LaporanBgn;

use App\Enums\JenisLaporanBgn;
use App\Models\LaporanBgn;
use App\Models\User;

/**
 * Layanan agregasi laporan BGN Lampiran 30a-30d (R07-2). Hanya DATA terstruktur (JSON); render PDF ada di R07-3.
 * Isi tiap lampiran disusun PenyusunPorsiBgn, PenyusunHarianBgn, PenyusunRingkasanBgn,
 * PenyusunAnggaranBgn, dan PenyusunPenerimaBgn.
 *
 * Aturan lintas laporan:
 *  - Otorisasi dilakukan pemanggil lewat LaporanBgnPolicy; service ini selalu memakai sppg_id eksplisit.
 *  - Investor (`$pengguna->isInvestor()`): data tersamar (30a: ambang k=5 ADR 2026-10-26; 30d-B: perihal memakai
 *    label baku, bukan teks bebas). 30b dan 30d-C tidak pernah sampai ke sini untuk investor (Policy 403).
 *  - Estimasi porsi per kelompok (Q-3) dan penerima belum terklasifikasi tidak ditebak (K2).
 *  - Tiap pemanggilan tercatat di audit_logs (siapa, jenis, periode, SPPG; tanpa isi data).
 */
class LaporanBgnService
{
    public const MAKS_HARI_PERIODE = 16;

    public function __construct(
        private readonly AgregasiLaporanBgn $agregasi,
        private readonly PenomoranLaporanService $penomoran,
    ) {}

    /** @return array<string, mixed> */
    public function susun(PermintaanLaporanBgn $permintaan, OpsiSusunLaporan $opsi): array
    {
        // GET hanya membaca: nomor tampil bila sudah pernah diterbitkan (POST nomor), tidak pernah diterbitkan di sini.
        $catatan = $permintaan->nomorTersimpan($this->penomoran);
        $this->auditAkses($permintaan, $opsi->pengguna, $catatan);

        $peringatan = [];
        $isi = $this->isiLaporan($permintaan, $opsi, $peringatan);
        $penandatangan = new PenandatanganLaporanBgn;

        foreach ($penandatangan->identitasKurang($permintaan->sppg, $permintaan->jenis) as $kolom) {
            $peringatan[] = ['kode' => 'identitas_sppg_belum_lengkap', 'pesan' => "Identitas SPPG belum lengkap: {$kolom}."];
        }

        return $permintaan->kepala() + [
            'nomor' => $catatan?->nomor,
            'sppg' => $penandatangan->identitas($permintaan->sppg),
            'penandatangan' => $penandatangan->penandatangan($permintaan, $opsi, $peringatan),
            'peringatan' => self::unik($peringatan),
        ] + $isi;
    }

    /**
     * Terbitkan nomor LPA periode (idempoten): panggilan ulang mengembalikan nomor yang sama. Hanya terbitan baru
     * yang dicatat di audit (`laporan_bgn_nomor_terbit`, tanpa isi data laporan).
     *
     * @return array<string, mixed>
     */
    public function terbitkanNomor(PermintaanLaporanBgn $permintaan, User $pengguna): array
    {
        abort_unless($permintaan->jenis->bernomor(), 404);

        [$catatan, $baru] = $permintaan->terbitkanNomor($this->penomoran, $pengguna);

        if ($baru) {
            (new CatatanAuditLaporan('laporan_bgn_nomor_terbit', $catatan, $permintaan->nilaiAuditTerbit($catatan)))
                ->simpan($pengguna, $permintaan->sppg);
        }

        return $permintaan->hasilTerbit($catatan, $baru);
    }

    private function auditAkses(PermintaanLaporanBgn $permintaan, User $pengguna, ?LaporanBgn $catatan): void
    {
        (new CatatanAuditLaporan('laporan_bgn_diakses', $permintaan->sppg, $permintaan->nilaiAuditAkses($catatan?->nomor)))
            ->simpan($pengguna, $permintaan->sppg);
    }

    /**
     * @param  list<array<string, string>>  $peringatan
     * @return array<string, mixed>
     */
    private function isiLaporan(PermintaanLaporanBgn $permintaan, OpsiSusunLaporan $opsi, array &$peringatan): array
    {
        $konteks = $permintaan->konteks($opsi->pengguna->isInvestor());

        return match ($permintaan->jenis) {
            JenisLaporanBgn::Porsi => $this->agregasi->penyusunPorsi()->susun($konteks, $peringatan),
            JenisLaporanBgn::Harian => $this->agregasi->penyusunHarian()->susun($konteks, $peringatan),
            JenisLaporanBgn::DuaMingguan, JenisLaporanBgn::BulananRingkasan => $this->agregasi->penyusunRingkasan()->susun($konteks, $peringatan),
            JenisLaporanBgn::BulananAnggaran => $this->agregasi->penyusunAnggaran()->susun($konteks, $peringatan),
            JenisLaporanBgn::BulananPenerima => $this->agregasi->penyusunPenerima()->susun($konteks, $peringatan),
        };
    }

    /**
     * @param  list<array<string, string>>  $peringatan
     * @return list<array<string, string>>
     */
    private static function unik(array $peringatan): array
    {
        $lihat = [];

        return array_values(array_filter($peringatan, function (array $p) use (&$lihat): bool {
            $kunci = $p['kode'].'|'.$p['pesan'];

            return ! isset($lihat[$kunci]) && ($lihat[$kunci] = true);
        }));
    }
}
