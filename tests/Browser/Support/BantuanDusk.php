<?php

namespace Tests\Browser\Support;

use Closure;
use Illuminate\Database\Eloquent\Factories\Factory;
use Illuminate\Database\Eloquent\Model;
use Laravel\Dusk\Browser;

/**
 * Bantuan penjelajahan bersama tes Browser (PBI): membuat data milik SPPG uji,
 * masuk sebagai operator, dan memeriksa daftar/detail kartu tanpa menyalin
 * urutan klik yang sama di setiap tes. Dipakai KasusDusk; $this->sppg dan
 * metode masuk()/buka()/bukaDetailKartu() disediakan kelas pemakai.
 */
trait BantuanDusk
{
    /**
     * Buat record milik SPPG uji lewat factory (state factory tetap bisa dirantai sebelum diteruskan).
     *
     * @template TModel of Model
     *
     * @param  Factory<TModel>  $factory
     * @param  array<string, mixed>  $atribut
     * @return TModel
     */
    protected function buat(Factory $factory, array $atribut = []): Model
    {
        return $factory->create(['sppg_id' => $this->sppg->id, ...$atribut]);
    }

    /** Masuk sebagai operator lalu jalankan aksi penjelajahan pada browser yang sama. */
    protected function jelajahi(Closure $aksi): void
    {
        $this->browse(function (Browser $browser) use ($aksi): void {
            $this->masuk($browser);
            $aksi($browser);
        });
    }

    /** Pastikan semua teks tampil di panel detail yang sedang terbuka. */
    protected function assertDetail(Browser $browser, string ...$teks): void
    {
        foreach ($teks as $satu) {
            $browser->assertSeeIn('.detail', $satu);
        }
    }

    /**
     * Dari daftar yang sudah terbuka: pindah ke tab $ruteTab, pastikan tersisa 1 data
     * berisi $terlihat dan tidak berisi $tersembunyi.
     */
    protected function periksaTab(Browser $browser, string $ruteTab, string $terlihat, string $tersembunyi): Browser
    {
        return $browser->click('a[href="#'.$ruteTab.'"]')
            ->waitForTextIn('.pager', '1 data')
            ->assertSeeIn('.cards', $terlihat)
            ->assertDontSeeIn('.cards', $tersembunyi);
    }

    /** Klik kartu pada daftar yang sudah terbuka, tunggu panel detail, lalu periksa isinya. */
    protected function klikKartu(Browser $browser, string $rute, int $id, string ...$teksDetail): void
    {
        $browser->click('.cards a[href="#'.$rute.'/'.$id.'"]')->waitFor('.detail');
        $this->assertDetail($browser, ...$teksDetail);
    }

    /**
     * Masuk lalu periksa satu atau beberapa detail kartu berurutan.
     * Setiap spesifikasi: [rute daftar, id kartu, teks pada kartu, ...teks yang harus tampil di detail].
     *
     * @param  list<string|int>  ...$spesifikasi
     */
    protected function periksaDetail(array ...$spesifikasi): void
    {
        $this->jelajahi(function (Browser $browser) use ($spesifikasi): void {
            foreach ($spesifikasi as $satu) {
                [$rute, $id, $teksKartu] = $satu;
                $teksDetail = array_slice($satu, 3);
                $this->bukaDetailKartu($browser, $rute, $id, $teksKartu);
                $this->assertDetail($browser, ...$teksDetail);
            }
        });
    }
}
