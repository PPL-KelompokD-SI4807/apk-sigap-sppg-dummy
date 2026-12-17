<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/**
 * Pemeriksaan mutu berhasil "Tidak Layak" (dibuat atau dikoreksi menjadi tidak layak).
 * Distribusi terkait ditahan; notifikasi ke Kepala SPPG dan Ahli Gizi.
 */
class MutuTidakLayak
{
    use Dispatchable;

    public readonly int $sppgId;

    public readonly int $pemeriksaanMutuId;

    public readonly int $jadwalProduksiId;

    public readonly string $tanggalProduksi;

    public readonly string $namaMenu;

    public readonly ?int $pemeriksaId;

    public readonly ?string $tindakanKorektif;

    public readonly int $jumlahDistribusiDitahan;

    /**
     * @param  array{sppgId:int, pemeriksaanMutuId:int, jadwalProduksiId:int, tanggalProduksi:string, namaMenu:string, pemeriksaId:?int, tindakanKorektif:?string, jumlahDistribusiDitahan:int}  $data
     */
    public function __construct(array $data)
    {
        $this->sppgId = $data['sppgId'];
        $this->pemeriksaanMutuId = $data['pemeriksaanMutuId'];
        $this->jadwalProduksiId = $data['jadwalProduksiId'];
        $this->tanggalProduksi = $data['tanggalProduksi'];
        $this->namaMenu = $data['namaMenu'];
        $this->pemeriksaId = $data['pemeriksaId'];
        $this->tindakanKorektif = $data['tindakanKorektif'];
        $this->jumlahDistribusiDitahan = $data['jumlahDistribusiDitahan'];
    }
}
