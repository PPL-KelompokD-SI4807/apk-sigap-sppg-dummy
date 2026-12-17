<?php

namespace Tests\Browser;

use App\Enums\Role;
use App\Models\PencairanDana;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 14, SCRUM-20. */
class Pbi14ValidasiPencairanTest extends KasusDusk
{
    protected function peran(): Role
    {
        return Role::Akuntan;
    }

    public function test_akuntan_memperbaiki_nominal_nol_dan_menyimpan_pencairan(): void
    {
        $sumber = 'Dana Uji Pencairan Baru';

        $this->browse(function (Browser $browser) use ($sumber): void {
            $this->masuk($browser);
            $this->buka($browser, '/keuangan/pencairan/baru')
                ->waitFor('input[name="nominal"]')
                ->type('sumber_dana', $sumber)
                ->type('nominal', '0')
                ->press('Simpan')
                ->waitForText('minimal Rp 1.')
                ->type('nominal', '125000')
                ->press('Simpan')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', $sumber)
                ->assertSeeIn('.detail', '125.000');
        });

        $pencairan = PencairanDana::where('sppg_id', $this->sppg->id)->where('sumber_dana', $sumber)->sole();
        self::assertSame(125000, (int) $pencairan->nominal);
    }
}
