<?php

namespace Tests\Browser;

use App\Enums\KelompokSasaran;
use App\Models\Menu;
use App\Models\StandarGizi;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/**
 * PBI 08, SCRUM-19 — Strategi Pengujian Otomatis (Laravel Dusk).
 *
 * Teknik desain kasus uji (black-box):
 * - Equivalence Partitioning:
 *   1. Status persetujuan menu (Disetujui vs Draf), sasaran, dan siklus.
 *   2. Filter kelompok sasaran memisahkan partisi Siswa, Balita, dan Semua.
 *   3. Pencarian berdasarkan atribut siklus (selain nama menu).
 * - Boundary Value Analysis:
 *   1. Nilai gizi tepat di batas minimum standar tetap berstatus "Seluruh nilai gizi sesuai standar.".
 *   2. Nilai energi 1 kkal di bawah minimum memunculkan lencana "Di bawah standar".
 *   3. Nilai energi 1 kkal di atas maksimum memunculkan lencana "Di atas standar".
 *   4. Pencarian tanpa kecocokan (0 hasil) menampilkan pesan kosong "Data tidak ditemukan.".
 */
class Pbi08MenuGiziTest extends KasusDusk
{
    public function test_menu_menampilkan_sasaran_siklus_dan_status_persetujuan(): void
    {
        $menu = Menu::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Nasi Sayur Uji Dusk',
            'siklus' => 'Siklus Uji A',
        ]);
        $draf = Menu::factory()->draf()->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Nasi Tahu Draf Dusk',
        ]);

        $this->browse(function (Browser $browser) use ($menu, $draf): void {
            $this->masuk($browser);
            $this->buka($browser, '/menu-gizi')
                ->waitForTextIn('.cards', 'Nasi Sayur Uji Dusk')
                ->assertSeeIn('.cards a[href="#/menu-gizi/'.$menu->id.'"]', 'Disetujui')
                ->assertSeeIn('.cards a[href="#/menu-gizi/'.$draf->id.'"]', 'Draf')
                ->click('.cards a[href="#/menu-gizi/'.$menu->id.'"]')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', 'Siswa')
                ->assertSeeIn('.detail', 'Siklus Uji A');
        });
    }

    public function test_filter_kelompok_sasaran_pencarian_siklus_dan_hasil_kosong(): void
    {
        Menu::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Menu Uji Siswa',
            'kelompok_sasaran' => KelompokSasaran::Siswa,
            'siklus' => 'Siklus Uji Alpha',
        ]);
        Menu::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Menu Uji Balita',
            'kelompok_sasaran' => KelompokSasaran::Balita,
            'siklus' => 'Siklus Uji Beta',
        ]);

        $this->browse(function (Browser $browser): void {
            $this->masuk($browser);
            $this->buka($browser, '/menu-gizi')
                ->waitForTextIn('.pager', '2 data')
                ->press('Balita')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Menu Uji Balita')
                ->assertDontSeeIn('.cards', 'Menu Uji Siswa')
                ->press('Semua')
                ->waitForTextIn('.pager', '2 data')
                ->type('input[type="search"]', 'Beta')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Menu Uji Balita')
                ->assertDontSeeIn('.cards', 'Menu Uji Siswa')
                ->clear('input[type="search"]')
                ->type('input[type="search"]', 'MENU_TIDAK_ADA_999')
                ->waitForTextIn('.cards', 'Data tidak ditemukan.');
        });
    }

    public function test_batas_standar_gizi_tepat_minimum_kurang_dan_lebih(): void
    {
        StandarGizi::forceCreate([
            'sppg_id' => $this->sppg->id,
            'kelompok_sasaran' => KelompokSasaran::Siswa,
            'energi_min' => 500,
            'energi_max' => 700,
            'protein_min' => 15,
            'protein_max' => 30,
            'lemak_min' => 10,
            'lemak_max' => 25,
            'karbohidrat_min' => 60,
            'karbohidrat_max' => 110,
            'serat_min' => 5,
            'serat_max' => 15,
        ]);

        $tepatBatas = Menu::factory()->gizi(500, 15, 10, 60, 5)->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Menu Batas Minimum Tepat',
            'kelompok_sasaran' => KelompokSasaran::Siswa,
        ]);
        $kurang = Menu::factory()->gizi(499, 20, 15, 80, 8)->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Menu Energi Kurang',
            'kelompok_sasaran' => KelompokSasaran::Siswa,
        ]);
        $lebih = Menu::factory()->gizi(701, 20, 15, 80, 8)->create([
            'sppg_id' => $this->sppg->id,
            'nama_menu' => 'Menu Energi Lebih',
            'kelompok_sasaran' => KelompokSasaran::Siswa,
        ]);

        $this->browse(function (Browser $browser) use ($tepatBatas, $kurang, $lebih): void {
            $this->masuk($browser);

            $this->buka($browser, '/menu-gizi/'.$tepatBatas->id)
                ->waitFor('.detail')
                ->waitForText('Seluruh nilai gizi sesuai standar.');

            $this->buka($browser, '/menu-gizi/'.$kurang->id)
                ->waitFor('.detail')
                ->waitForText('Di bawah standar');

            $this->buka($browser, '/menu-gizi/'.$lebih->id)
                ->waitFor('.detail')
                ->waitForText('Di atas standar');
        });
    }
}
