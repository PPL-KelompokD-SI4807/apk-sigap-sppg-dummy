<?php

namespace Tests\Browser;

use App\Models\TitikLayanan;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 04, SCRUM-16. */
class Pbi04TitikLayananTest extends KasusDusk
{
    public function test_titik_layanan_memvalidasi_form_sebelum_menyimpan_dan_dapat_dicari(): void
    {
        $nama = 'Sekolah Fiktif Dusk';

        $this->browse(function (Browser $browser) use ($nama): void {
            $this->masuk($browser);
            $this->buka($browser, '/titik-layanan/baru')
                ->waitFor('input[name="nama"]')
                ->press('Simpan')
                ->waitForText('Nama titik layanan wajib diisi.')
                ->type('nama', $nama)
                ->select('jenis', 'sekolah')
                ->type('alamat', 'Jalan Fiktif Dusk Nomor 4')
                ->type('pic_nama', 'PIC Fiktif')
                ->press('Simpan')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', 'Jalan Fiktif Dusk Nomor 4');

            $this->buka($browser, '/titik-layanan')
                ->waitFor('input[type="search"]')
                ->type('input[type="search"]', $nama)
                ->waitForTextIn('.cards', $nama);
        });

        self::assertTrue(TitikLayanan::where('sppg_id', $this->sppg->id)->where('nama', $nama)->exists());
    }
}
