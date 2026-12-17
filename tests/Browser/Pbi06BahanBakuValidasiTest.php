<?php

namespace Tests\Browser;

use App\Models\BahanBaku;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/**
 * PBI 06, SCRUM-17 — Data Bahan Baku.
 *
 * Strategi pengujian black-box (Equivalence Partitioning & Boundary Value Analysis):
 * - Partisi status stok (aturan aktual: stok <= stok_minimum):
 *   1) stok == stok_minimum (nilai batas tepat: 20 vs 20) -> masuk tab Stok menipis + alert "Stok menipis:".
 *   2) stok == stok_minimum + 1 (batas aman terdekat: 21 vs 20) -> tidak masuk Stok menipis + "Stok aman.".
 * - Partisi status kedaluwarsa (aturan aktual: kedaluwarsa_terdekat <= hari ini + 3 hari):
 *   1) kedaluwarsa_terdekat = +3 hari (nilai batas tepat) -> masuk tab Kedaluwarsa dekat + peringatan FEFO.
 *   2) kedaluwarsa_terdekat = +4 hari (batas aman terdekat) -> tidak masuk tab Kedaluwarsa dekat.
 */
class Pbi06BahanBakuValidasiTest extends KasusDusk
{
    /** Bahan partisi stok: satuan kg, stok dan ambang minimum sesuai nilai batas yang diuji. */
    private function bahanStok(string $nama, int $stok, int $minimum): BahanBaku
    {
        return $this->buat(BahanBaku::factory(), ['nama' => $nama, 'satuan' => 'kg', 'stok' => $stok, 'stok_minimum' => $minimum]);
    }

    /** Bahan partisi kedaluwarsa: stok aman (30 vs minimum 10), kedaluwarsa terdekat $hari hari lagi. */
    private function bahanKedaluwarsa(string $nama, int $hari): BahanBaku
    {
        return $this->buat(BahanBaku::factory(), [
            'nama' => $nama, 'satuan' => 'liter', 'stok' => 30, 'stok_minimum' => 10,
            'kedaluwarsa_terdekat' => now()->addDays($hari)->toDateString(),
        ]);
    }

    /**
     * Buka daftar bahan (2 data), masuk tab batas, lalu buka detail bahan yang terlihat
     * dan pastikan teks peringatannya tampil.
     *
     * @param  array{0: string, 1: string}  $nama  [terlihat di tab, tersembunyi dari tab]
     */
    private function periksaTabBatas(string $tab, array $nama, int $idTerlihat, string $teksDetail): void
    {
        $this->jelajahi(function (Browser $browser) use ($tab, $nama, $idTerlihat, $teksDetail): void {
            $this->buka($browser, '/bahan-baku')->waitForTextIn('.pager', '2 data');
            $this->periksaTab($browser, $tab, $nama[0], $nama[1]);
            $this->klikKartu($browser, '/bahan-baku', $idTerlihat);
            $browser->waitForText($teksDetail);
        });
    }

    public function test_batas_stok_sama_dengan_minimum_masuk_menipis_dan_di_atasnya_aman(): void
    {
        $tepat = $this->bahanStok('Garam Uji Batas Tepat', 20, 20);
        $aman = $this->bahanStok('Gula Uji Batas Aman', 21, 20);

        $this->periksaTabBatas('/bahan-baku/stok-menipis', ['Garam Uji Batas Tepat', 'Gula Uji Batas Aman'], $tepat->id, 'Stok menipis:');

        $this->jelajahi(function (Browser $browser) use ($aman): void {
            $this->buka($browser, '/bahan-baku/'.$aman->id)->waitFor('.detail');
            $this->assertDetail($browser, '21 kg');
            $browser->waitForText('Stok aman.');
        });
    }

    public function test_batas_kedaluwarsa_tiga_hari_masuk_tab_dan_empat_hari_aman(): void
    {
        $batasDekat = $this->bahanKedaluwarsa('Susu Uji Batas 3 Hari', 3);
        $this->bahanKedaluwarsa('Minyak Uji Batas 4 Hari', 4);

        $this->periksaTabBatas('/bahan-baku/kedaluwarsa-dekat', ['Susu Uji Batas 3 Hari', 'Minyak Uji Batas 4 Hari'], $batasDekat->id, 'FEFO');
    }
}
