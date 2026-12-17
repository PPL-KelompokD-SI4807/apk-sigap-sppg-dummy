<?php

namespace Tests\Browser;

use App\Models\BahanBaku;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 06, SCRUM-17. */
class Pbi06BahanBakuTest extends KasusDusk
{
    public function test_tab_stok_menipis_memisahkan_bahan_di_bawah_ambang(): void
    {
        $bahan = BahanBaku::factory()->stokMenipis()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Beras Uji Menipis',
            'satuan' => 'kg',
        ]);
        BahanBaku::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Beras Uji Aman',
            'stok' => 50,
            'stok_minimum' => 20,
        ]);

        $this->browse(function (Browser $browser) use ($bahan): void {
            $this->masuk($browser);
            $this->buka($browser, '/bahan-baku')
                ->waitForTextIn('.cards', 'Beras Uji Aman')
                ->assertSeeIn('.cards', 'Beras Uji Menipis')
                ->click('a[href="#/bahan-baku/stok-menipis"]')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Beras Uji Menipis')
                ->assertDontSeeIn('.cards', 'Beras Uji Aman')
                ->click('.cards a[href="#/bahan-baku/'.$bahan->id.'"]')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', '3 kg')
                ->waitForText('Stok menipis:');
        });
    }
}
