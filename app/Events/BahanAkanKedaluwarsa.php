<?php

namespace App\Events;

use Illuminate\Foundation\Events\Dispatchable;

/** Bahan baku (stok > 0) kedaluwarsa dalam N hari atau sudah lewat (sekali per bahan+tanggal per hari). */
class BahanAkanKedaluwarsa
{
    use Dispatchable, IsiMuatanEvent;

    public readonly int $sppgId;

    public readonly int $bahanBakuId;

    public readonly string $nama;

    public readonly string $satuan;

    public readonly string $stok;

    public readonly string $tanggalKedaluwarsa;

    public readonly int $sisaHari;

    /**
     * @param  array{sppgId:int, bahanBakuId:int, nama:string, satuan:string, stok:string, tanggalKedaluwarsa:string, sisaHari:int}  $data
     */
    public function __construct(array $data)
    {
        $this->isiMuatan($data);
    }
}
