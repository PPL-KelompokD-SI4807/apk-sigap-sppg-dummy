<?php

namespace App\Services\LaporanBgn;

/** Dependensi agregasi penyusun lampiran laporan BGN. */
final class AgregasiLaporanBgn
{
    public readonly RingkasanKeuanganService $keuangan;

    public readonly KlasifikasiPenerimaService $penerima;

    public readonly PorsiProduksiService $porsi;

    public function __construct(RingkasanKeuanganService $keuangan, KlasifikasiPenerimaService $penerima, PorsiProduksiService $porsi)
    {
        $this->keuangan = $keuangan;
        $this->penerima = $penerima;
        $this->porsi = $porsi;
    }

    public function penyusunPorsi(): PenyusunPorsiBgn
    {
        return new PenyusunPorsiBgn($this);
    }

    public function penyusunHarian(): PenyusunHarianBgn
    {
        return new PenyusunHarianBgn($this);
    }

    public function penyusunRingkasan(): PenyusunRingkasanBgn
    {
        return new PenyusunRingkasanBgn($this);
    }

    public function penyusunAnggaran(): PenyusunAnggaranBgn
    {
        return new PenyusunAnggaranBgn($this);
    }

    public function penyusunPenerima(): PenyusunPenerimaBgn
    {
        return new PenyusunPenerimaBgn($this);
    }
}
