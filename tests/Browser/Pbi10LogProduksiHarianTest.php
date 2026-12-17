<?php

namespace Tests\Browser;

use App\Models\JadwalProduksi;
use App\Models\LogProduksi;
use App\Models\Menu;
use Tests\Browser\Support\KasusDusk;

/** PBI 10, SCRUM-12. */
class Pbi10LogProduksiHarianTest extends KasusDusk
{
    public function test_log_produksi_menunjukkan_realisasi_dan_capaian_terhadap_target(): void
    {
        $menu = $this->buat(Menu::factory(), ['nama_menu' => 'Menu Uji Log Produksi']);
        $jadwal = $this->buat(JadwalProduksi::factory(), ['menu_id' => $menu->id, 'target_porsi' => 400]);
        $log = $this->buat(LogProduksi::factory(), [
            'jadwal_produksi_id' => $jadwal->id,
            'realisasi_porsi' => 300,
            'kendala' => 'Kompor cadangan dipakai',
        ]);

        $this->periksaDetail(['/log-produksi', $log->id, 'Menu Uji Log Produksi', '300', '75%', 'Kompor cadangan dipakai']);
    }
}
