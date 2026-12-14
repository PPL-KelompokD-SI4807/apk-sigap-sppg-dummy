<?php

namespace Tests\Browser;

use App\Models\Armada;
use App\Models\Pengemudi;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 12, SCRUM-9. */
class Pbi12ArmadaPengemudiTest extends KasusDusk
{
    public function test_filter_armada_servis_dan_tab_pengemudi(): void
    {
        $servis = Armada::factory()->servis()->create(['sppg_id' => $this->sppg->id, 'plat_nomor' => 'B 4102 TST']);
        $tersedia = Armada::factory()->create(['sppg_id' => $this->sppg->id, 'plat_nomor' => 'B 4103 TST']);
        $pengemudi = Pengemudi::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Pengemudi Fiktif',
            'no_hp' => '0812-0000-0012',
        ]);

        $this->browse(function (Browser $browser) use ($servis, $tersedia, $pengemudi): void {
            $this->masuk($browser);
            $this->buka($browser, '/armada')
                ->waitForTextIn('.pager', '2 data')
                ->press('Servis')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', $servis->plat_nomor)
                ->assertDontSeeIn('.cards', $tersedia->plat_nomor)
                ->click('a[href="#/pengemudi"]')
                ->waitForTextIn('.cards', 'Pengemudi Fiktif')
                ->click('.cards a[href="#/pengemudi/'.$pengemudi->id.'"]')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', '0812-0000-0012');
        });
    }
}
