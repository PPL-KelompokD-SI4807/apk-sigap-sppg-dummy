<?php

namespace App\Events;

use App\Models\PengajuanMenu;
use Illuminate\Contracts\Events\ShouldDispatchAfterCommit;
use Illuminate\Foundation\Events\Dispatchable;

/**
 * Basis event pengajuan menu (diajukan/diputuskan): muatan bersama berupa
 * identitas pengajuan dan ringkasan biaya. Hanya nilai skalar (aman
 * diserialisasi ke antrean); dipancarkan setelah transaksi commit.
 */
abstract class MenuPengajuanEvent implements ShouldDispatchAfterCommit
{
    use Dispatchable, IsiMuatanEvent;

    public readonly int $id;

    public readonly int $sppgId;

    public readonly int $menuId;

    public readonly string $namaMenu;

    public readonly float $biayaPerPorsi;

    public readonly int $jumlahPorsi;

    public readonly float $totalBiaya;

    /**
     * @param  array{id:int, sppgId:int, menuId:int, namaMenu:string, biayaPerPorsi:float, jumlahPorsi:int, totalBiaya:float}  $data
     */
    public function __construct(array $data)
    {
        $this->isiMuatan(array_intersect_key($data, array_flip([
            'id', 'sppgId', 'menuId', 'namaMenu', 'biayaPerPorsi', 'jumlahPorsi', 'totalBiaya',
        ])));
    }

    /**
     * Muatan bersama dari model pengajuan; $namaMenu dipasok pemanggil karena
     * sumbernya berbeda (relasi menu saat diajukan, snapshot rincian saat diputuskan).
     *
     * @return array{id:int, sppgId:int, menuId:int, namaMenu:string, biayaPerPorsi:float, jumlahPorsi:int, totalBiaya:float}
     */
    protected static function dataDasar(PengajuanMenu $p, string $namaMenu): array
    {
        return [
            'id' => (int) $p->id,
            'sppgId' => (int) $p->sppg_id,
            'menuId' => (int) $p->menu_id,
            'namaMenu' => $namaMenu,
            'biayaPerPorsi' => (float) $p->biaya_per_porsi,
            'jumlahPorsi' => (int) $p->jumlah_porsi,
            'totalBiaya' => (float) $p->total_biaya,
        ];
    }

    /** @return array<string, mixed> */
    protected function identitasMenu(): array
    {
        return [
            'id' => $this->id,
            'sppg_id' => $this->sppgId,
            'menu_id' => $this->menuId,
            'nama_menu' => $this->namaMenu,
        ];
    }

    /** @return array<string, mixed> */
    protected function biayaMenu(): array
    {
        return [
            'biaya_per_porsi' => $this->biayaPerPorsi,
            'jumlah_porsi' => $this->jumlahPorsi,
            'total_biaya' => $this->totalBiaya,
        ];
    }
}
