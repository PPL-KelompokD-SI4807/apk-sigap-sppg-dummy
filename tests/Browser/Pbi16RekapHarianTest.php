<?php

namespace Tests\Browser;

use App\Enums\Role;
use App\Models\FeedbackKeluhan;
use App\Models\PencairanDana;
use App\Models\Pengeluaran;
use App\Models\RekapHarian;
use App\Models\Sppg;
use App\Services\Rekap\DailySummaryService;
use Laravel\Dusk\Browser;
use Tests\Browser\Support\KasusDusk;

/** PBI 16 Laporan Rekapitulasi Harian Operasional, diuji lewat web sebagai Kepala SPPG. Data fiktif. */
class Pbi16RekapHarianTest extends KasusDusk
{
    protected function peran(): Role
    {
        return Role::KepalaSppg;
    }

    /** Isi keuangan (serapan 40%) dan satu keluhan kritis hari ini, lalu susun snapshot rekap hari ini. */
    private function susunRekapHariIni(): RekapHarian
    {
        $hariIni = now('Asia/Jakarta');

        PencairanDana::factory()->create([
            'sppg_id' => $this->sppg->id,
            'periode' => $hariIni->format('Y-m'),
            'tanggal_cair' => $hariIni->copy()->startOfMonth()->toDateString(),
            'nominal' => 100_000_000,
        ]);
        Pengeluaran::factory()->create([
            'sppg_id' => $this->sppg->id,
            'tanggal' => $hariIni->toDateString(),
            'nominal' => 40_000_000,
        ]);
        FeedbackKeluhan::factory()->kritis()->create(['sppg_id' => $this->sppg->id, 'created_at' => $hariIni]);

        return app(DailySummaryService::class)->susun($this->sppg->id, $hariIni->toDateString());
    }

    public function test_riwayat_menampilkan_snapshot_dan_tidak_memuat_sppg_lain(): void
    {
        $rekap = $this->susunRekapHariIni();
        RekapHarian::factory()->create(['sppg_id' => Sppg::factory()->create()->id]);

        $this->browse(function (Browser $browser) use ($rekap): void {
            $this->masuk($browser);
            $tautan = '.cards a[href="#/rekap-harian/'.$rekap->id.'"]';
            $this->buka($browser, '/rekap-harian')
                ->waitFor($tautan)
                ->assertSeeIn($tautan, 'serapan 40%')
                ->assertSeeIn($tautan, 'Menunggu dikirim')
                ->assertSeeIn('.pager', '1 data');
        });
    }

    public function test_detail_rekap_menampilkan_indikator_utama_dari_data_hari_itu(): void
    {
        $rekap = $this->susunRekapHariIni();

        $this->browse(function (Browser $browser) use ($rekap): void {
            $this->masuk($browser);
            $this->buka($browser, '/rekap-harian/'.$rekap->id)
                ->waitFor('[data-kpi="anggaran"]')
                ->assertSeeIn('[data-kpi="anggaran"]', 'Terserap 40%')
                ->assertSeeIn('[data-kpi="keluhan"]', '1 kritis')
                ->assertPresent('[data-kpi="porsi"]')
                ->assertPresent('[data-kpi="distribusi"]')
                ->assertPresent('[data-kpi="mutu"]')
                ->assertPresent('[data-kpi="stok"]');
        });
    }

    public function test_kepala_sppg_menyimpan_catatan_pada_rekap(): void
    {
        $rekap = $this->susunRekapHariIni();
        $catatan = 'Catatan uji Dusk: serapan sesuai rencana';

        $this->browse(function (Browser $browser) use ($rekap, $catatan): void {
            $this->masuk($browser);
            $this->buka($browser, '/rekap-harian/'.$rekap->id)
                ->waitFor('#f-catatan')
                ->type('#f-catatan', $catatan)
                ->press('Simpan catatan')
                ->waitUsing(5, 100, fn () => RekapHarian::query()->withoutGlobalScopes()->find($rekap->id)?->catatan === $catatan, 'Catatan rekap belum tersimpan.');
        });
    }

    public function test_kepala_sppg_menyusun_rekap_hari_ini_lewat_formulir(): void
    {
        $this->browse(function (Browser $browser): void {
            $this->masuk($browser);
            $this->buka($browser, '/rekap-harian/baru')
                ->waitFor('textarea[name="catatan"]')
                ->type('catatan', 'Rekap disusun manual (uji Dusk)')
                ->press('Simpan')
                ->waitFor('.detail')
                ->assertSeeIn('.detail', self::NAMA);
        });

        $rekap = RekapHarian::query()->withoutGlobalScopes()
            ->where('sppg_id', $this->sppg->id)
            ->whereDate('tanggal', now('Asia/Jakarta')->toDateString())
            ->first();

        $this->assertNotNull($rekap, 'Rekap hari ini harus tersimpan.');
        $this->assertSame('Rekap disusun manual (uji Dusk)', $rekap->catatan);
    }
}
