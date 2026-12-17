<?php

namespace Tests\Browser;

use App\Enums\Role;
use App\Models\JadwalProduksi;
use App\Models\LogProduksi;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 10, SCRUM-12. */
class Pbi10ValidasiLogProduksiTest extends KasusDusk
{
    protected function peran(): Role
    {
        return Role::Relawan;
    }

    public function test_log_menolak_form_tanpa_realisasi_dan_tidak_menawarkan_jadwal_mendatang(): void
    {
        $tanggal = now('Asia/Jakarta')->subDay()->toDateString();
        $hariDepan = now('Asia/Jakarta')->addDays(2)->toDateString();
        $tersedia = JadwalProduksi::factory()->tanggal($tanggal)->create(['sppg_id' => $this->sppg->id]);
        $mendatang = JadwalProduksi::factory()->tanggal($hariDepan)->create(['sppg_id' => $this->sppg->id]);

        $this->browse(function (Browser $browser) use ($tersedia, $mendatang): void {
            $this->masuk($browser);
            $select = 'select[name="jadwal_produksi_id"]';
            $this->buka($browser, '/log-produksi/baru')
                ->waitUsing(5, 100, fn () => $browser->resolver->findOrFail($select)->isEnabled()
                    && $browser->element($select.' option[value="'.$tersedia->id.'"]') !== null)
                ->assertMissing($select.' option[value="'.$mendatang->id.'"]')
                ->select('jadwal_produksi_id', (string) $tersedia->id)
                ->press('Simpan')
                ->waitForText('Realisasi porsi wajib diisi.');
        });

        self::assertSame(0, LogProduksi::where('sppg_id', $this->sppg->id)->count());
    }
}
