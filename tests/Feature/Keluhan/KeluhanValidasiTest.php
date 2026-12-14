<?php

namespace Tests\Feature\Keluhan;

use App\Enums\RelawanUnit;
use App\Enums\Role;
use App\Models\FeedbackKeluhan;
use App\Models\JadwalProduksi;
use App\Models\Sppg;
use App\Models\TitikLayanan;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Tests\Support\SkenarioOperasional;
use Tests\TestCase;

class KeluhanValidasiTest extends TestCase
{
    use RefreshDatabase, SkenarioOperasional;

    private int $sppgA;

    private int $sppgB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sppgA = $this->createSppg('SPPG A');
        $this->sppgB = $this->createSppg('SPPG B');
    }

    /** @param array<string, mixed> $override */
    private function payload(array $override = []): array
    {
        return array_merge([
            'sumber' => 'guru',
            'kategori' => 'rasa',
            'deskripsi' => 'Sayur terlalu asin untuk porsi siang',
        ], $override);
    }

    public function test_batas_panjang_deskripsi_2000_diterima_dan_2001_ditolak(): void
    {
        $relawan = $this->pengguna(Role::Relawan, $this->sppgA, RelawanUnit::Dapur);
        $this->masukPenuh($relawan);

        $this->postJson('/api/v1/keluhan', $this->payload(['deskripsi' => str_repeat('a', 2000)]))
            ->assertCreated();

        $this->postJson('/api/v1/keluhan', $this->payload(['deskripsi' => str_repeat('a', 2001)]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('deskripsi');
    }

    public function test_admin_wajib_memilih_sppg_yang_aktif_saat_buat_keluhan(): void
    {
        $admin = $this->pengguna(Role::Admin, $this->sppgA);
        $sppgDihapus = $this->createSppg('SPPG Dihapus');
        Sppg::query()->whereKey($sppgDihapus)->delete();
        $this->masukPenuh($admin);

        $this->postJson('/api/v1/keluhan', $this->payload())
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sppg_id');

        $this->postJson('/api/v1/keluhan', $this->payload(['sppg_id' => $sppgDihapus]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('sppg_id');

        $this->postJson('/api/v1/keluhan', $this->payload(['sppg_id' => $this->sppgA]))
            ->assertCreated()
            ->assertJsonPath('data.sppg_id', $this->sppgA);
    }

    public function test_relasi_titik_atau_jadwal_yang_dihapus_lunak_ditolak(): void
    {
        $relawan = $this->pengguna(Role::Relawan, $this->sppgA, RelawanUnit::Dapur);
        $titik = TitikLayanan::factory()->create(['sppg_id' => $this->sppgA]);
        $jadwal = JadwalProduksi::factory()->create(['sppg_id' => $this->sppgA]);
        $titik->delete();
        $jadwal->delete();
        $this->masukPenuh($relawan);

        $this->postJson('/api/v1/keluhan', $this->payload(['titik_layanan_id' => $titik->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('titik_layanan_id');

        $this->postJson('/api/v1/keluhan', $this->payload(['jadwal_produksi_id' => $jadwal->id]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors('jadwal_produksi_id');
    }

    public function test_prioritas_boolean_dan_ai_draft_tidak_valid_ditolak_saat_store(): void
    {
        $relawan = $this->pengguna(Role::Relawan, $this->sppgA, RelawanUnit::Dapur);
        $this->masukPenuh($relawan);

        $this->postJson('/api/v1/keluhan', $this->payload([
            'prioritas' => 'darurat_palsu',
            'batch_tidak_diketahui' => 'bukan_boolean',
            'ai_draft_id' => 'bukan-uuid',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['prioritas', 'batch_tidak_diketahui', 'ai_draft_id']);

        $this->postJson('/api/v1/keluhan', $this->payload([
            'ai_draft_id' => '00000000-0000-0000-0000-000000000000',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('ai_draft_id');
    }

    public function test_validasi_update_tindak_lanjut_dan_status_untuk_kepala_sppg(): void
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $keluhan = FeedbackKeluhan::factory()->create(['sppg_id' => $this->sppgA]);
        $this->masukPenuh($kepala);

        $this->patchJson("/api/v1/keluhan/{$keluhan->id}", [
            'status' => 'status_tidak_ada',
            'tindak_lanjut' => str_repeat('b', 2001),
            'ai_draft_id' => 'bukan-uuid',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['status', 'tindak_lanjut', 'ai_draft_id']);

        $this->patchJson("/api/v1/keluhan/{$keluhan->id}", [
            'tindak_lanjut' => str_repeat('b', 2000),
        ])->assertOk();
    }

    public function test_validasi_update_admin_menolak_enum_dan_relasi_lintas_sppg(): void
    {
        $admin = $this->pengguna(Role::Admin, $this->sppgA);
        $keluhan = FeedbackKeluhan::factory()->create(['sppg_id' => $this->sppgA]);
        $titikLain = TitikLayanan::factory()->create(['sppg_id' => $this->sppgB]);
        $jadwalLain = JadwalProduksi::factory()->create(['sppg_id' => $this->sppgB]);
        $this->masukPenuh($admin);

        $this->patchJson("/api/v1/keluhan/{$keluhan->id}", [
            'sumber' => 'alien',
            'kategori' => 'bukan_kategori',
            'prioritas' => 'bukan_prioritas',
            'titik_layanan_id' => $titikLain->id,
            'jadwal_produksi_id' => $jadwalLain->id,
            'deskripsi' => str_repeat('c', 2001),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors([
                'sumber',
                'kategori',
                'prioritas',
                'titik_layanan_id',
                'jadwal_produksi_id',
                'deskripsi',
            ]);
    }
}
