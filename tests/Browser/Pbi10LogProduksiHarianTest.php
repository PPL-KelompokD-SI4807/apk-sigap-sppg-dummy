<?php

namespace Tests\Browser;

use App\Models\JadwalProduksi;
use App\Models\LogProduksi;
use App\Models\Menu;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 10, SCRUM-12. */
class Pbi10LogProduksiHarianTest extends KasusDusk
{
    public function test_log_produksi_menunjukkan_realisasi_dan_capaian_terhadap_target(): void
    {
        $menu = Menu::factory()->create(['sppg_id' => $this->sppg->id, 'nama_menu' => 'Menu Uji Log Produksi']);
        $jadwal = JadwalProduksi::factory()->create([
            'sppg_id' => $this->sppg->id,
            'menu_id' => $menu->id,
            'target_porsi' => 400,
        ]);
        $log = LogProduksi::factory()->create([
            'sppg_id' => $this->sppg->id,
            'jadwal_produksi_id' => $jadwal->id,
            'realisasi_porsi' => 300,
            'kendala' => 'Kompor cadangan dipakai',
        ]);

        $this->browse(function (Browser $browser) use ($log): void {
            $this->masuk($browser);
            $this->bukaDetailKartu($browser, '/log-produksi', $log->id, 'Menu Uji Log Produksi')
                ->assertSeeIn('.detail', '300')
                ->assertSeeIn('.detail', '75%')
                ->assertSeeIn('.detail', 'Kompor cadangan dipakai');
        });
    }
}
