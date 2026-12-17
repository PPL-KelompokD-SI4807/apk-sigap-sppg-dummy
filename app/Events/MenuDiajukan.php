<?php

namespace App\Events;

use App\Models\PengajuanMenu;

/** Menu diajukan ke investor (notifikasi ke investor pemilik SPPG via pivot investor_sppg). */
class MenuDiajukan extends MenuPengajuanEvent
{
    public static function dari(PengajuanMenu $p, string $namaMenu): self
    {
        return new self(self::dataDasar($p, $namaMenu));
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return $this->identitasMenu() + $this->biayaMenu();
    }
}
