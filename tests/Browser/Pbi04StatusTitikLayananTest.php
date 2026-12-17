<?php

namespace Tests\Browser;

use App\Models\TitikLayanan;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 04, SCRUM-16. */
class Pbi04StatusTitikLayananTest extends KasusDusk
{
    public function test_menonaktifkan_titik_layanan_memperbarui_status_di_daftar(): void
    {
        $titik = TitikLayanan::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Titik Uji Nonaktif',
            'is_active' => true,
        ]);
        $rute = '/titik-layanan/'.$titik->id;

        $this->browse(function (Browser $browser) use ($rute): void {
            $this->masuk($browser);
            $this->buka($browser, $rute)
                ->waitForText('Ubah')
                ->press('Ubah')
                ->waitFor('select[name="is_active"]')
                ->select('is_active', 'false')
                ->press('Simpan perubahan')
                ->waitForTextIn('.detail', 'Nonaktif');

            $tautan = '.cards a[href="#'.$rute.'"]';
            $this->buka($browser, '/titik-layanan')
                ->waitFor($tautan)
                ->assertSeeIn($tautan, 'Nonaktif');
        });

        self::assertFalse($titik->refresh()->is_active);
    }
}
