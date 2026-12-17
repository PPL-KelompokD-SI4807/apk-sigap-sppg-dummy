<?php

namespace Tests\Browser;

use App\Models\JadwalDistribusi;
use App\Models\JadwalProduksi;
use App\Models\Menu;
use App\Models\TitikLayanan;
use Tests\Browser\Support\KasusDusk;

/** PBI 09, SCRUM-11. */
class Pbi09JadwalProduksiDistribusiTest extends KasusDusk
{
    public function test_jadwal_menunjukkan_target_produksi_dan_alokasi_ke_titik_layanan(): void
    {
        $menu = $this->buat(Menu::factory(), ['nama_menu' => 'Menu Uji Jadwal']);
        $produksi = $this->buat(JadwalProduksi::factory(), ['menu_id' => $menu->id, 'target_porsi' => 380]);
        $titik = $this->buat(TitikLayanan::factory(), ['nama' => 'Sekolah Uji Jadwal']);
        $distribusi = $this->buat(JadwalDistribusi::factory(), [
            'jadwal_produksi_id' => $produksi->id,
            'titik_layanan_id' => $titik->id,
            'jumlah_porsi' => 180,
        ]);

        $this->periksaDetail(
            ['/jadwal', $produksi->id, 'Menu Uji Jadwal', '380'],
            ['/jadwal/distribusi', $distribusi->id, 'Sekolah Uji Jadwal', '180'],
        );
    }
}
