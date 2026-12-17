<?php

namespace Tests\Browser;

use App\Enums\StatusPerjalanan;
use App\Models\JadwalDistribusi;
use App\Models\NotifikasiPerjalanan;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 02, SCRUM-14. */
class Pbi02StatusPerjalananTest extends KasusDusk
{
    public function test_menandai_perjalanan_tiba_menyimpan_status_final(): void
    {
        $jadwal = JadwalDistribusi::factory()->berangkat()->create(['sppg_id' => $this->sppg->id]);
        $perjalanan = NotifikasiPerjalanan::factory()->dalamPerjalanan()->create([
            'sppg_id' => $this->sppg->id,
            'jadwal_distribusi_id' => $jadwal->id,
            'dipicu_oleh' => $this->operator->id,
        ]);

        $this->browse(function (Browser $browser) use ($perjalanan): void {
            $this->masuk($browser);
            $this->buka($browser, '/notifikasi-perjalanan/'.$perjalanan->id)
                ->waitForText('Tandai tiba')
                ->press('Tandai tiba')
                ->waitFor('[role="dialog"]')
                ->press('Ya, ubah')
                ->waitUntilMissing('[role="dialog"]')
                ->waitForTextIn('.detail', 'Tiba')
                ->assertSeeIn('.detail', 'Waktu tiba')
                ->assertDontSee('Tandai tiba');
        });

        $perjalanan->refresh();
        self::assertSame(StatusPerjalanan::Tiba, $perjalanan->status_perjalanan);
        self::assertNotNull($perjalanan->waktu_tiba);
    }
}
