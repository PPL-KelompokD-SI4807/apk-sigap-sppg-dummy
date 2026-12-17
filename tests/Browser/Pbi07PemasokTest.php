<?php

namespace Tests\Browser;

use App\Models\Pemasok;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 07, SCRUM-18. */
class Pbi07PemasokTest extends KasusDusk
{
    public function test_pencarian_pemasok_memfilter_daftar_dan_membuka_kontak_yang_tepat(): void
    {
        $pemasok = $this->buat(Pemasok::factory(), [
            'nama' => 'Pemasok Dusk Anggrek',
            'jenis_bahan' => 'Beras organik',
            'kontak' => '0812-0000-0011',
        ]);
        $this->buat(Pemasok::factory(), ['nama' => 'Pemasok Dusk Melati']);

        $this->jelajahi(function (Browser $browser) use ($pemasok): void {
            $this->buka($browser, '/pemasok')
                ->waitForTextIn('.pager', '2 data')
                ->type('input[type="search"]', 'Anggrek')
                ->waitForTextIn('.pager', '1 data')
                ->assertSeeIn('.cards', 'Pemasok Dusk Anggrek')
                ->assertDontSeeIn('.cards', 'Pemasok Dusk Melati');
            $this->klikKartu($browser, '/pemasok', $pemasok->id, 'Beras organik', '0812-0000-0011');
        });
    }
}
