<?php

namespace Tests\Browser;

use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 01 Data Pengguna (Login Akun), SCRUM-23. */
class Pbi01LoginTest extends KasusDusk
{
    public function test_form_masuk_menolak_identitas_dan_sandi_kosong(): void
    {
        $this->browse(function (Browser $browser): void {
            $browser->visit('/')
                ->waitFor('.login form')
                ->press('Masuk')
                ->assertSeeIn('.login form', 'Wajib diisi.')
                ->assertMissing(self::INPUT_KODE)
                ->assertCookieMissing('sigap_sesi');
        });
    }

    public function test_kode_salah_ditolak_dan_kode_benar_membuka_sesi_yang_bisa_diakhiri(): void
    {
        $this->browse(function (Browser $browser): void {
            $kode = $this->mintaKode($browser);
            $browser->assertCookieMissing('sigap_sesi')
                ->type('kode', $kode === '000000' ? '111111' : '000000')
                ->press('Verifikasi')
                ->waitForText('Kode salah atau kedaluwarsa.')
                ->assertCookieMissing('sigap_sesi')
                ->type('kode', $kode)
                ->press('Verifikasi')
                ->waitForText(self::NAMA)
                ->refresh()
                ->waitForText(self::NAMA)
                ->click('a[href="#/sesi"]')
                ->waitForText('Keluar dari browser ini')
                ->press('Keluar dari browser ini')
                ->waitFor('[role="dialog"] .btn-primary')
                ->click('[role="dialog"] .btn-primary')
                ->waitForText('Masuk SiGAP SPPG')
                ->assertCookieMissing('sigap_sesi')
                ->visit('/#/sesi')
                ->waitForText('Masuk SiGAP SPPG');
        });
    }
}
