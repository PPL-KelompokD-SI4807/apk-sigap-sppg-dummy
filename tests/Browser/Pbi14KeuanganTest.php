<?php

namespace Tests\Browser;

use App\Models\PencairanDana;
use App\Models\Pengeluaran;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 14, SCRUM-20. */
class Pbi14KeuanganTest extends KasusDusk
{
    public function test_pencairan_dan_pengeluaran_memperlihatkan_nominal_sumber_dan_status(): void
    {
        $pencairan = PencairanDana::factory()->create([
            'sppg_id' => $this->sppg->id,
            'sumber_dana' => 'Dana Fiktif Dusk',
            'nominal' => 1500000,
            'no_referensi' => 'REF-DUSK-014',
        ]);
        $pengeluaran = Pengeluaran::factory()->create([
            'sppg_id' => $this->sppg->id,
            'pencairan_dana_id' => $pencairan->id,
            'uraian' => 'Pembelian bahan uji Dusk',
            'nominal' => 125000,
        ]);

        $this->browse(function (Browser $browser) use ($pencairan, $pengeluaran): void {
            $this->masuk($browser);
            $tautanPencairan = '.cards a[href="#/keuangan/pencairan/'.$pencairan->id.'"]';
            $this->buka($browser, '/keuangan/pencairan')
                ->waitFor($tautanPencairan)
                ->assertSeeIn($tautanPencairan, 'Dana Fiktif Dusk')
                ->click($tautanPencairan)
                ->waitFor('.detail')
                ->assertSeeIn('.detail', '1.500.000')
                ->assertSeeIn('.detail', 'REF-DUSK-014');

            $tautanPengeluaran = '.cards a[href="#/keuangan/pengeluaran/'.$pengeluaran->id.'"]';
            $this->buka($browser, '/keuangan/pengeluaran')
                ->waitFor($tautanPengeluaran)
                ->assertSeeIn($tautanPengeluaran, 'Pembelian bahan uji Dusk')
                ->click($tautanPengeluaran)
                ->waitFor('.detail')
                ->assertSeeIn('.detail', '125.000')
                ->assertSeeIn('.detail', 'Disetujui');
        });
    }
}
