<?php

namespace App\Events;

use App\Models\PengajuanMenu;
use Illuminate\Support\Str;

/** Investor memutuskan pengajuan menu (notifikasi ke ahli gizi SPPG). */
class MenuDiputuskan extends MenuPengajuanEvent
{
    public readonly string $keputusan;

    public readonly ?string $catatan;

    /**
     * @param  array{id:int, sppgId:int, menuId:int, namaMenu:string, keputusan:string, catatan:?string, biayaPerPorsi:float, jumlahPorsi:int, totalBiaya:float}  $data
     */
    public function __construct(array $data)
    {
        parent::__construct($data);
        $this->keputusan = $data['keputusan'];
        $this->catatan = $data['catatan'];
    }

    public static function dari(PengajuanMenu $p): self
    {
        return new self(self::dataDasar($p, (string) ($p->rincian['menu']['nama_menu'] ?? '')) + [
            'keputusan' => $p->status->value,
            'catatan' => $p->catatan_keputusan === null ? null : Str::limit($p->catatan_keputusan, 300),
        ]);
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->identitasMenu() + [
            'keputusan' => $this->keputusan,
            'catatan' => $this->catatan,
        ] + $this->biayaMenu();
    }
}
