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
        $bahan = $this->buat(BahanBaku::factory()->stokMenipis(), ['nama' => 'Beras Uji Menipis', 'satuan' => 'kg']);
        $this->buat(BahanBaku::factory(), ['nama' => 'Beras Uji Aman', 'stok' => 50, 'stok_minimum' => 20]);

        $this->jelajahi(function (Browser $browser) use ($bahan): void {
            $this->buka($browser, '/bahan-baku')
                ->waitForTextIn('.cards', 'Beras Uji Aman')
                ->assertSeeIn('.cards', 'Beras Uji Menipis');
            $this->periksaTab($browser, '/bahan-baku/stok-menipis', 'Beras Uji Menipis', 'Beras Uji Aman');
            $this->klikKartu($browser, '/bahan-baku', $bahan->id, '3 kg');
            $browser->waitForText('Stok menipis:');
        });
    }
}
