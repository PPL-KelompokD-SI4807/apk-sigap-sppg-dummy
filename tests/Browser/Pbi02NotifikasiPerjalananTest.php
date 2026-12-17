<?php

namespace Tests\Browser;

use App\Models\JadwalDistribusi;
use App\Models\NotifikasiPerjalanan;
use App\Models\TitikLayanan;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 02, SCRUM-14. */
class Pbi02NotifikasiPerjalananTest extends KasusDusk
{
    public function test_kepala_membuka_riwayat_dan_rincian_notifikasi_perjalanan(): void
    {
        $titik = TitikLayanan::factory()->create(['sppg_id' => $this->sppg->id, 'nama' => 'Sekolah Uji Perjalanan']);
        $jadwal = JadwalDistribusi::factory()->berangkat()->create([
            'sppg_id' => $this->sppg->id,
            'titik_layanan_id' => $titik->id,
            'tanggal_distribusi' => now('Asia/Jakarta')->toDateString(),
        ]);
        $notifikasi = NotifikasiPerjalanan::factory()->create([
            'sppg_id' => $this->sppg->id,
            'jadwal_distribusi_id' => $jadwal->id,
            'dipicu_oleh' => $this->operator->id,
            'pesan' => 'Notifikasi uji untuk PIC sekolah.',
        ]);

        $this->browse(function (Browser $browser) use ($notifikasi): void {
            $this->masuk($browser);
            $tautan = '.cards a[href="#/notifikasi-perjalanan/'.$notifikasi->id.'"]';
            $this->buka($browser, '/notifikasi-perjalanan')
                ->waitFor($tautan)
                ->assertSeeIn($tautan, 'Sekolah Uji Perjalanan')
                ->click($tautan)
                ->waitFor('.detail')
                ->assertSeeIn('.detail', 'Terkirim')
                ->assertSeeIn('.detail', '30 menit')
                ->assertSeeIn('.detail', 'Notifikasi uji untuk PIC sekolah.');
        });
    }
}
