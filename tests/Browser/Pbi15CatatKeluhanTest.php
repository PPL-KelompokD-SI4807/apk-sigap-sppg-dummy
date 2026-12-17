<?php

namespace Tests\Browser;

use App\Enums\PrioritasKeluhan;
use App\Enums\Role;
use App\Models\FeedbackKeluhan;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 15, pencatatan keluhan lewat formulir web oleh Relawan (hak Tambah). Data fiktif. */
class Pbi15CatatKeluhanTest extends KasusDusk
{
    protected function peran(): Role
    {
        return Role::Relawan;
    }

    private function cari(string $deskripsi): ?FeedbackKeluhan
    {
        return FeedbackKeluhan::query()->withoutGlobalScopes()
            ->where('sppg_id', $this->sppg->id)
            ->where('deskripsi', $deskripsi)
            ->first();
    }

    /** Buka formulir keluhan, pilih kategori, dan pastikan label prioritas otomatisnya tampil. */
    private function bukaFormKeluhan(Browser $browser, string $kategori, string $teksPrioritas): Browser
    {
        return $this->buka($browser, '/keluhan/baru')
            ->waitFor('textarea[name="deskripsi"]')
            ->select('kategori', $kategori)
            ->waitForText($teksPrioritas);
    }

    public function test_relawan_mencatat_keluhan_biasa_dengan_prioritas_otomatis_rendah(): void
    {
        $deskripsi = 'Sambal terasa terlalu asin (uji Dusk)';

        $this->jelajahi(function (Browser $browser) use ($deskripsi): void {
            $this->bukaFormKeluhan($browser, 'rasa', 'Prioritas otomatis: Rendah.')
                ->type('deskripsi', $deskripsi)
                ->press('Simpan')
                ->waitFor('.detail');
            $this->assertDetail($browser, $deskripsi, 'Rendah');
        });

        $keluhan = $this->cari($deskripsi);
        $this->assertNotNull($keluhan);
        $this->assertSame(PrioritasKeluhan::Rendah, $keluhan->prioritas);
        $this->assertNull($keluhan->dieskalasi_pada);
    }

    public function test_keluhan_kritis_wajib_batch_atau_ditandai_batch_tidak_diketahui(): void
    {
        $deskripsi = 'Lauk berbau basi pada kotak kelima (uji Dusk)';

        $this->jelajahi(function (Browser $browser) use ($deskripsi): void {
            $this->bukaFormKeluhan($browser, 'makanan_basi', 'Prioritas otomatis: KRITIS')
                ->type('deskripsi', $deskripsi)
                ->press('Simpan')
                ->waitForText('Keluhan kritis wajib dikaitkan dengan batch');

            $this->assertNull($this->cari($deskripsi), 'Keluhan kritis tanpa batch tidak boleh tersimpan.');

            $browser->press('Batch tidak diketahui')
                ->press('Simpan')
                ->waitFor('.detail')
                ->assertSee('Keluhan KRITIS');
        });

        $keluhan = $this->cari($deskripsi);
        $this->assertNotNull($keluhan);
        $this->assertSame(PrioritasKeluhan::Kritis, $keluhan->prioritas);
        $this->assertNotNull($keluhan->dieskalasi_pada);
        $this->assertNull($keluhan->jadwal_produksi_id);
    }
}
