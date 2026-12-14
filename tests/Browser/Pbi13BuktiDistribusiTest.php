<?php

namespace Tests\Browser;

use App\Models\BuktiDistribusi;
use App\Models\JadwalDistribusi;
use App\Models\TitikLayanan;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 13, SCRUM-10. */
class Pbi13BuktiDistribusiTest extends KasusDusk
{
    public function test_bukti_distribusi_menunjukkan_penerima_dan_selisih_porsi(): void
    {
        $titik = TitikLayanan::factory()->create(['sppg_id' => $this->sppg->id, 'nama' => 'Sekolah Uji Serah Terima']);
        $jadwal = JadwalDistribusi::factory()->create([
            'sppg_id' => $this->sppg->id,
            'titik_layanan_id' => $titik->id,
            'tanggal_distribusi' => now('Asia/Jakarta')->toDateString(),
            'jumlah_porsi' => 120,
        ]);
        $bukti = BuktiDistribusi::factory()->create([
            'sppg_id' => $this->sppg->id,
            'jadwal_distribusi_id' => $jadwal->id,
            'porsi_diterima' => 115,
            'nama_pic' => 'PIC Uji Serah Terima',
            'no_berita_acara' => 'BA-DUSK-013',
            'catatan_selisih' => 'Lima kemasan dikembalikan',
        ]);

        $this->browse(function (Browser $browser) use ($bukti): void {
            $this->masuk($browser);
            $tautan = '.cards a[href="#/bukti-distribusi/'.$bukti->id.'"]';
            $this->buka($browser, '/bukti-distribusi')
                ->waitFor($tautan)
                ->assertSeeIn($tautan, '115/120 porsi')
                ->click($tautan)
                ->waitFor('.detail')
                ->assertSeeIn('.detail', 'PIC Uji Serah Terima')
                ->assertSeeIn('.detail', 'BA-DUSK-013')
                ->assertSeeIn('.detail', 'Lima kemasan dikembalikan');
        });
    }
}
