<?php

namespace Tests\Browser;

use App\Models\BahanBaku;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/**
 * PBI 06, SCRUM-17 — Data Bahan Baku.
 *
 * Strategi pengujian black-box (Equivalence Partitioning & Boundary Value Analysis):
 * - Partisi status stok (aturan aktual: stok <= stok_minimum):
 *   1) stok == stok_minimum (nilai batas tepat: 20 vs 20) -> masuk tab Stok menipis + alert "Stok menipis:".
 *   2) stok == stok_minimum + 1 (batas aman terdekat: 21 vs 20) -> tidak masuk Stok menipis + "Stok aman.".
 * - Partisi status kedaluwarsa (aturan aktual: kedaluwarsa_terdekat <= hari ini + 3 hari):
 *   1) kedaluwarsa_terdekat = +3 hari (nilai batas tepat) -> masuk tab Kedaluwarsa dekat + peringatan FEFO.
 *   2) kedaluwarsa_terdekat = +4 hari (batas aman terdekat) -> tidak masuk tab Kedaluwarsa dekat.
 */
class Pbi06BahanBakuValidasiTest extends KasusDusk
{
    public function test_batas_stok_sama_dengan_minimum_masuk_menipis_dan_di_atasnya_aman(): void
    {
        $tepat = BahanBaku::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Garam Uji Batas Tepat',
            'satuan' => 'kg',
            'stok' => 20,
            'stok_minimum' => 20,
        ]);
        $aman = BahanBaku::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Gula Uji Batas Aman',
            'satuan' => 'kg',
            'stok' => 21,
            'stok_minimum' => 20,
        ]);

        $this->browse(function (Browser $browser) use ($tepat, $aman): void {
            $this->masuk($browser);
            $this->buka($browser, '/bahan-baku')
                ->waitForTextIn('.pager', '2 data')
                ->click('a[href="#/bahan-baku/stok-menipis"]')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Garam Uji Batas Tepat')
                ->assertDontSeeIn('.cards', 'Gula Uji Batas Aman')
                ->click('.cards a[href="#/bahan-baku/'.$tepat->id.'"]')
                ->waitFor('.detail')
                ->waitForText('Stok menipis:');

            $this->buka($browser, '/bahan-baku/'.$aman->id)
                ->waitFor('.detail')
                ->assertSeeIn('.detail', '21 kg')
                ->waitForText('Stok aman.');
        });
    }

    public function test_batas_kedaluwarsa_tiga_hari_masuk_tab_dan_empat_hari_aman(): void
    {
        $batasDekat = BahanBaku::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Susu Uji Batas 3 Hari',
            'satuan' => 'liter',
            'stok' => 30,
            'stok_minimum' => 10,
            'kedaluwarsa_terdekat' => now()->addDays(3)->toDateString(),
        ]);
        BahanBaku::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Minyak Uji Batas 4 Hari',
            'satuan' => 'liter',
            'stok' => 30,
            'stok_minimum' => 10,
            'kedaluwarsa_terdekat' => now()->addDays(4)->toDateString(),
        ]);

        $this->browse(function (Browser $browser) use ($batasDekat): void {
            $this->masuk($browser);
            $this->buka($browser, '/bahan-baku')
                ->waitForTextIn('.pager', '2 data')
                ->click('a[href="#/bahan-baku/kedaluwarsa-dekat"]')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Susu Uji Batas 3 Hari')
                ->assertDontSeeIn('.cards', 'Minyak Uji Batas 4 Hari')
                ->click('.cards a[href="#/bahan-baku/'.$batasDekat->id.'"]')
                ->waitFor('.detail')
                ->waitForText('FEFO');
        });
    }
}
