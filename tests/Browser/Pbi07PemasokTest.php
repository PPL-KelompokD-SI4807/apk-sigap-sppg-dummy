<?php

namespace Tests\Browser;

use App\Enums\JenisPemasok;
use App\Models\Pemasok;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/**
 * PBI 07, SCRUM-18 — Strategi Pengujian Otomatis (Laravel Dusk).
 *
 * Teknik desain kasus uji (black-box):
 * - Equivalence Partitioning:
 *   1. Pencarian nama pemasok dan pembukaan detail kontak yang tepat.
 *   2. Filter jenis pemasok memisahkan partisi Petani, Koperasi, dan Semua.
 *   3. Status aktif/nonaktif memisahkan kartu tanpa lencana dan berlencana "Nonaktif".
 *   4. Pencarian berdasarkan atribut jenis_bahan (di luar nama pemasok).
 * - Boundary Value Analysis:
 *   1. Kata kunci pencarian tanpa kecocokan (0 hasil) menampilkan pesan kosong "Data tidak ditemukan.".
 */
class Pbi07PemasokTest extends KasusDusk
{
    public function test_pencarian_pemasok_memfilter_daftar_dan_membuka_kontak_yang_tepat(): void
    {
        $pemasok = Pemasok::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Pemasok Dusk Anggrek',
            'jenis_bahan' => 'Beras organik',
            'kontak' => '0812-0000-0011',
        ]);
        Pemasok::factory()->create(['sppg_id' => $this->sppg->id, 'nama' => 'Pemasok Dusk Melati']);

        $this->browse(function (Browser $browser) use ($pemasok): void {
            $this->masuk($browser);
            $this->buka($browser, '/pemasok')
                ->waitForTextIn('.pager', '2 data')
                ->type('input[type="search"]', 'Anggrek')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Pemasok Dusk Anggrek')
                ->assertDontSeeIn('.cards', 'Pemasok Dusk Melati')
                ->click('.cards a[href="#/pemasok/'.$pemasok->id.'"]')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', 'Beras organik')
                ->assertSeeIn('.detail', '0812-0000-0011');
        });
    }

    public function test_filter_jenis_pemasok_memisahkan_partisi_dan_kembali_ke_semua(): void
    {
        Pemasok::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Pemasok Uji Petani',
            'jenis' => JenisPemasok::Petani,
        ]);
        Pemasok::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Pemasok Uji Koperasi',
            'jenis' => JenisPemasok::Koperasi,
        ]);

        $this->browse(function (Browser $browser): void {
            $this->masuk($browser);
            $this->buka($browser, '/pemasok')
                ->waitForTextIn('.pager', '2 data')
                ->press('Petani')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Pemasok Uji Petani')
                ->assertDontSeeIn('.cards', 'Pemasok Uji Koperasi')
                ->press('Koperasi')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Pemasok Uji Koperasi')
                ->assertDontSeeIn('.cards', 'Pemasok Uji Petani')
                ->press('Semua')
                ->waitForTextIn('.pager', '2 data')
                ->assertSeeIn('.cards', 'Pemasok Uji Petani')
                ->assertSeeIn('.cards', 'Pemasok Uji Koperasi');
        });
    }

    public function test_badge_nonaktif_pencarian_jenis_bahan_dan_hasil_kosong(): void
    {
        $aktif = Pemasok::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Pemasok Uji Aktif',
            'jenis' => JenisPemasok::Nelayan,
            'jenis_bahan' => 'Ikan laut segar',
            'is_active' => true,
        ]);
        $nonaktif = Pemasok::factory()->create([
            'sppg_id' => $this->sppg->id,
            'nama' => 'Pemasok Uji Nonaktif',
            'jenis' => JenisPemasok::Umkm,
            'jenis_bahan' => 'Tahu kuning',
            'is_active' => false,
        ]);

        $this->browse(function (Browser $browser) use ($aktif, $nonaktif): void {
            $this->masuk($browser);
            $this->buka($browser, '/pemasok')
                ->waitForTextIn('.pager', '2 data')
                ->assertSeeIn('.cards a[href="#/pemasok/'.$nonaktif->id.'"]', 'Nonaktif')
                ->assertDontSeeIn('.cards a[href="#/pemasok/'.$aktif->id.'"]', 'Nonaktif')
                ->type('input[type="search"]', 'Ikan laut segar')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Pemasok Uji Aktif')
                ->assertDontSeeIn('.cards', 'Pemasok Uji Nonaktif')
                ->clear('input[type="search"]')
                ->type('input[type="search"]', 'TIDAK_ADA_PEMASOK_999')
                ->waitForTextIn('.cards', 'Data tidak ditemukan.');
        });
    }
}
