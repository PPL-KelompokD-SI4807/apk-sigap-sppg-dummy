<?php

namespace Tests\Browser;

use App\Models\JadwalProduksi;
use App\Models\Menu;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 09, SCRUM-11. */
class Pbi09FilterJadwalProduksiTest extends KasusDusk
{
    public function test_filter_jadwal_produksi_hanya_menampilkan_jadwal_selesai(): void
    {
        $menuSelesai = Menu::factory()->create(['sppg_id' => $this->sppg->id, 'nama_menu' => 'Menu Produksi Selesai']);
        JadwalProduksi::factory()->selesai()->create(['sppg_id' => $this->sppg->id, 'menu_id' => $menuSelesai->id]);
        $menuRencana = Menu::factory()->create(['sppg_id' => $this->sppg->id, 'nama_menu' => 'Menu Produksi Rencana']);
        JadwalProduksi::factory()->create(['sppg_id' => $this->sppg->id, 'menu_id' => $menuRencana->id]);

        $this->browse(function (Browser $browser): void {
            $this->masuk($browser);
            $this->buka($browser, '/jadwal')
                ->waitForTextIn('.pager', '2 data')
                ->assertSeeIn('.cards', 'Menu Produksi Rencana')
                ->press('Selesai')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Menu Produksi Selesai')
                ->assertDontSeeIn('.cards', 'Menu Produksi Rencana');
        });
    }
}
