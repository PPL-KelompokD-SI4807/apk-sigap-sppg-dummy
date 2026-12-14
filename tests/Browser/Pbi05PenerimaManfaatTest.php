<?php

namespace Tests\Browser;

use App\Models\PenerimaManfaat;
use App\Models\Sppg;
use App\Models\TitikLayanan;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 05, SCRUM-8. */
class Pbi05PenerimaManfaatTest extends KasusDusk
{
    public function test_penerima_manfaat_ditampilkan_bersama_titik_layanan_dan_dibatasi_per_sppg(): void
    {
        $titik = TitikLayanan::factory()->create(['sppg_id' => $this->sppg->id, 'nama' => 'Sekolah Fiktif Penerima']);
        $penerima = PenerimaManfaat::factory()->create([
            'sppg_id' => $this->sppg->id,
            'titik_layanan_id' => $titik->id,
            'nama' => 'F. Uji',
            'catatan_alergi' => 'Alergi kacang',
        ]);
        $sppgLain = Sppg::factory()->create();
        PenerimaManfaat::factory()->create(['sppg_id' => $sppgLain->id, 'nama' => 'L. Fiktif']);

        $this->browse(function (Browser $browser) use ($penerima): void {
            $this->masuk($browser);
            $this->buka($browser, '/penerima-manfaat')
                ->waitForTextIn('.cards', 'F. Uji')
                ->assertDontSeeIn('.cards', 'L. Fiktif')
                ->click('.cards a[href="#/penerima-manfaat/'.$penerima->id.'"]')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', 'Sekolah Fiktif Penerima')
                ->assertSeeIn('.detail', 'Alergi kacang');
        });
    }
}
