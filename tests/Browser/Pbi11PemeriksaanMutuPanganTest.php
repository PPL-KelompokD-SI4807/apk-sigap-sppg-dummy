<?php

namespace Tests\Browser;

use App\Models\JadwalProduksi;
use App\Models\Menu;
use App\Models\PemeriksaanMutu;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 11, SCRUM-13. */
class Pbi11PemeriksaanMutuPanganTest extends KasusDusk
{
    public function test_filter_hasil_mutu_dan_peringatan_distribusi_untuk_batch_tidak_layak(): void
    {
        $menu = Menu::factory()->create(['sppg_id' => $this->sppg->id, 'nama_menu' => 'Menu Mutu Uji']);
        $jadwal = JadwalProduksi::factory()->create(['sppg_id' => $this->sppg->id, 'menu_id' => $menu->id]);
        $layak = PemeriksaanMutu::factory()->layak()->create([
            'sppg_id' => $this->sppg->id,
            'jadwal_produksi_id' => $jadwal->id,
            'waktu_pemeriksaan' => now()->subHour(),
        ]);
        $tidakLayak = PemeriksaanMutu::factory()->tidakLayak()->create([
            'sppg_id' => $this->sppg->id,
            'jadwal_produksi_id' => $jadwal->id,
        ]);

        $this->browse(function (Browser $browser) use ($layak, $tidakLayak): void {
            $this->masuk($browser);
            $lulus = '.cards a[href="#/mutu/'.$layak->id.'"]';
            $gagal = '.cards a[href="#/mutu/'.$tidakLayak->id.'"]';
            $this->buka($browser, '/mutu')
                ->waitFor($lulus)
                ->assertPresent($gagal)
                ->press('Tidak layak')
                ->waitForTextIn('.pager', '1 data')
                ->assertMissing($lulus)
                ->click($gagal)
                ->waitForText('keberangkatan distribusi untuk jadwal ini ditahan')
                ->assertSeeIn('.detail', 'Masak ulang dan periksa ulang');
        });
    }
}
