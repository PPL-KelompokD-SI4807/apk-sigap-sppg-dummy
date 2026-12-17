<?php

namespace Tests\Browser;

use App\Models\BahanBaku;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/**
 * PBI 06, SCRUM-17 — Strategi Pengujian Otomatis (Laravel Dusk).
 *
 * Teknik desain kasus uji (black-box):
 * - Equivalence Partitioning:
 *   1. Bahan stok di bawah ambang vs aman pada tab Stok menipis.
 *   2. Bahan akan kedaluwarsa vs aman kedaluwarsa pada tab Kedaluwarsa dekat.
 * - Boundary Value Analysis:
 *   1. Stok tepat sama dengan stok minimum (20 vs 20) bersifat inklusif dan masuk Stok menipis.
 *   2. Stok 1 unit di atas minimum (21 vs 20) berstatus aman ("Stok aman.").
 *   3. Kedaluwarsa tepat 3 hari lagi (+3 hari) masuk tab Kedaluwarsa dekat dengan catatan FEFO.
 *   4. Kedaluwarsa 4 hari lagi (+4 hari) tidak masuk tab Kedaluwarsa dekat.
 */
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

    public function test_batas_stok_sama_dengan_minimum_masuk_menipis_dan_di_atasnya_aman(): void
    {
        $batasMenipis = BahanBaku::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Tepung Uji Batas 20',
            'satuan' => 'kg',
            'stok' => 20,
            'stok_minimum' => 20,
        ]);
        $aman = BahanBaku::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Gula Uji Batas 21',
            'satuan' => 'kg',
            'stok' => 21,
            'stok_minimum' => 20,
        ]);

        $this->browse(function (Browser $browser) use ($batasMenipis, $aman): void {
            $this->masuk($browser);
            $this->buka($browser, '/bahan-baku')
                ->waitForTextIn('.pager', '2 data')
                ->click('a[href="#/bahan-baku/stok-menipis"]')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Tepung Uji Batas 20')
                ->assertDontSeeIn('.cards', 'Gula Uji Batas 21')
                ->click('.cards a[href="#/bahan-baku/'.$batasMenipis->id.'"]')
                ->waitFor('.detail')
                ->waitForText('Stok menipis:');

            $this->buka($browser, '/bahan-baku/'.$aman->id)
                ->waitFor('.detail')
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
