<?php

namespace Tests\Browser;

use App\Enums\Role;
use App\Enums\StatusKeluhan;
use App\Models\FeedbackKeluhan;
use App\Models\Sppg;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 15 Data Feedback dan Keluhan, alur baca dan tindak lanjut lewat web sebagai Ahli Gizi. Data fiktif. */
class Pbi15KeluhanTest extends KasusDusk
{
    protected function peran(): Role
    {
        return Role::AhliGizi;
    }

    /** @param array<string, mixed> $ubah */
    private function buatKeluhan(array $ubah = [], bool $kritis = false): FeedbackKeluhan
    {
        $pabrik = FeedbackKeluhan::factory();

        if ($kritis) {
            $pabrik = $pabrik->kritis();
        }

        return $pabrik->create(array_merge(['sppg_id' => $this->sppg->id], $ubah));
    }

    private function muatKeluhan(int $id): FeedbackKeluhan
    {
        return FeedbackKeluhan::query()->withoutGlobalScopes()->findOrFail($id);
    }

    public function test_daftar_menampilkan_keluhan_kritis_dan_dibatasi_per_sppg(): void
    {
        $this->buatKeluhan(['deskripsi' => 'Sayur terlalu lembek']);
        $this->buatKeluhan([], kritis: true);
        $this->buatKeluhan(['sppg_id' => Sppg::factory()->create()->id, 'deskripsi' => 'Keluhan SPPG Lain']);

        $this->browse(function (Browser $browser): void {
            $this->masuk($browser);
            $this->buka($browser, '/keluhan')
                ->waitForText('1 keluhan kritis masih terbuka.')
                ->waitForTextIn('.cards', 'Makanan Basi')
                ->assertSeeIn('.cards', 'Lauk ayam berbau basi')
                ->assertSeeIn('.cards', 'Sayur terlalu lembek')
                ->assertDontSeeIn('.cards', 'Keluhan SPPG Lain');
        });
    }

    public function test_detail_keluhan_kritis_menandai_batch_tidak_diketahui(): void
    {
        $kritis = $this->buatKeluhan([], kritis: true);

        $this->browse(function (Browser $browser) use ($kritis): void {
            $this->masuk($browser);
            $this->buka($browser, '/keluhan')
                ->waitFor('.cards a[href="#/keluhan/'.$kritis->id.'"]')
                ->click('.cards a[href="#/keluhan/'.$kritis->id.'"]')
                ->waitFor('.detail')
                ->assertSee('Keluhan KRITIS')
                ->assertSee('batch tidak diketahui')
                ->assertSeeIn('.detail', 'Lauk ayam berbau basi');
        });
    }

    public function test_ahli_gizi_memproses_keluhan_baru_menjadi_diproses(): void
    {
        $keluhan = $this->buatKeluhan(['deskripsi' => 'Porsi nasi kurang untuk kelas 6']);

        $this->browse(function (Browser $browser) use ($keluhan): void {
            $this->masuk($browser);
            $this->buka($browser, '/keluhan/'.$keluhan->id)
                ->waitFor('.detail')
                ->clickLink('Proses keluhan')
                ->waitFor('select[name="status"]')
                ->select('status', 'diproses')
                ->press('Simpan perubahan')
                ->waitUsing(5, 100, fn () => $this->muatKeluhan($keluhan->id)->status === StatusKeluhan::Diproses, 'Status keluhan belum berubah.');
        });

        $this->assertSame($this->operator->id, (int) $this->muatKeluhan($keluhan->id)->ditangani_oleh);
    }

    public function test_status_selesai_wajib_catatan_tindak_lanjut(): void
    {
        $keluhan = $this->buatKeluhan(['status' => StatusKeluhan::Diproses, 'deskripsi' => 'Lauk terasa asin']);

        $this->browse(function (Browser $browser) use ($keluhan): void {
            $this->masuk($browser);
            $this->buka($browser, '/keluhan/'.$keluhan->id.'/ubah')
                ->waitFor('select[name="status"]')
                ->select('status', 'selesai')
                ->press('Simpan perubahan')
                ->waitForText('Catatan tindak lanjut wajib diisi saat status selesai.');

            $this->assertSame(StatusKeluhan::Diproses, $this->muatKeluhan($keluhan->id)->status);

            $browser->type('tindak_lanjut', 'Resep bumbu sudah disesuaikan oleh tim dapur')
                ->press('Simpan perubahan')
                ->waitUsing(5, 100, fn () => $this->muatKeluhan($keluhan->id)->status === StatusKeluhan::Selesai, 'Keluhan belum selesai.');
        });

        $this->assertNotNull($this->muatKeluhan($keluhan->id)->selesai_pada);
    }
}
