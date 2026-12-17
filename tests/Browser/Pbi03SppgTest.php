<?php

namespace Tests\Browser;

use App\Models\Sppg;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 03, SCRUM-15. */
class Pbi03SppgTest extends KasusDusk
{
    public function test_kepala_mengubah_kapasitas_sppg_sendiri_dari_web(): void
    {
        $kode = $this->sppg->kode;
        $this->browse(function (Browser $browser) use ($kode): void {
            $this->masuk($browser);
            $this->buka($browser, '/sppg')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', $kode)
                ->press('Ubah')
                ->waitFor('input[name="kapasitas_porsi_harian"]')
                ->assertDisabled('input[name="kode"]')
                ->type('kapasitas_porsi_harian', '1250')
                ->press('Simpan perubahan')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', '1.250');
        });

        $sppg = Sppg::findOrFail($this->sppg->id);
        self::assertSame(1250, (int) $sppg->kapasitas_porsi_harian);
        self::assertSame($kode, $sppg->kode);
    }
}
