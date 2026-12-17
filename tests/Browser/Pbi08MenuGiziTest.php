<?php

namespace Tests\Browser;

use App\Models\Menu;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 08, SCRUM-19. */
class Pbi08MenuGiziTest extends KasusDusk
{
    public function test_menu_menampilkan_sasaran_siklus_dan_status_persetujuan(): void
    {
        $menu = Menu::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Nasi Sayur Uji Dusk',
            'siklus' => 'Siklus Uji A',
        ]);
        $draf = Menu::factory()->draf()->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Nasi Tahu Draf Dusk',
        ]);

        $this->browse(function (Browser $browser) use ($menu, $draf): void {
            $this->masuk($browser);
            $this->buka($browser, '/menu-gizi')
                ->waitForTextIn('.cards', 'Nasi Sayur Uji Dusk')
                ->assertSeeIn('.cards a[href="#/menu-gizi/'.$menu->id.'"]', 'Disetujui')
                ->assertSeeIn('.cards a[href="#/menu-gizi/'.$draf->id.'"]', 'Draf')
                ->click('.cards a[href="#/menu-gizi/'.$menu->id.'"]')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', 'Siswa')
                ->assertSeeIn('.detail', 'Siklus Uji A');
        });
    }
}
