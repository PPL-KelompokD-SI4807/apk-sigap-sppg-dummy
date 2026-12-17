<?php

namespace Tests\Browser;

use App\Models\JadwalDistribusi;
use App\Models\JadwalProduksi;
use App\Models\Menu;
use App\Models\TitikLayanan;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 09, SCRUM-11. */
class Pbi09JadwalProduksiDistribusiTest extends KasusDusk
{
    public function test_jadwal_menunjukkan_target_produksi_dan_alokasi_ke_titik_layanan(): void
    {
        $menu = Menu::factory()->create(['sppg_id' => $this->sppg->id, 'nama_menu' => 'Menu Uji Jadwal']);
        $produksi = JadwalProduksi::factory()->create([
            'sppg_id' => $this->sppg->id,
            'menu_id' => $menu->id,
            'target_porsi' => 380,
        ]);
        $titik = TitikLayanan::factory()->create(['sppg_id' => $this->sppg->id, 'nama' => 'Sekolah Uji Jadwal']);
        $distribusi = JadwalDistribusi::factory()->create([
            'sppg_id' => $this->sppg->id,
            'jadwal_produksi_id' => $produksi->id,
            'titik_layanan_id' => $titik->id,
            'jumlah_porsi' => 180,
        ]);

        $this->browse(function (Browser $browser) use ($produksi, $distribusi): void {
            $this->masuk($browser);
            $this->bukaDetailKartu($browser, '/jadwal', $produksi->id, 'Menu Uji Jadwal')
                ->assertSeeIn('.detail', '380');

            $this->bukaDetailKartu($browser, '/jadwal/distribusi', $distribusi->id, 'Sekolah Uji Jadwal')
                ->assertSeeIn('.detail', '180');
        });
    }
}
