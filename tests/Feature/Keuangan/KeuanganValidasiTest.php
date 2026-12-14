<?php

namespace Tests\Feature\Keuangan;

use App\Enums\Role;
use App\Models\Pemasok;
use App\Models\PencairanDana;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Storage;
use Tests\Support\SkenarioOperasional;
use Tests\TestCase;

class KeuanganValidasiTest extends TestCase
{
    use RefreshDatabase, SkenarioOperasional;

    private int $sppgA;

    private User $akuntan;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('uploads');
        Carbon::setTestNow(Carbon::parse('2026-11-20 09:00:00', 'Asia/Jakarta'));
        $this->sppgA = $this->createSppg('SPPG A');
        $this->akuntan = $this->pengguna(Role::Akuntan, $this->sppgA);
        config(['operasional.keuangan.ambang_persetujuan_pengeluaran' => PHP_INT_MAX]);
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** @param array<string, mixed> $o */
    private function pencairan(array $o = []): array
    {
        return array_merge([
            'periode' => '2026-11',
            'sumber_dana' => 'BGN Tahap I',
            'nominal' => 10_000_000,
            'tanggal_cair' => '2026-11-02',
            'no_referensi' => 'REF-FIKTIF-01',
        ], $o);
    }

    /** @param array<string, mixed> $o */
    private function pengeluaran(array $o = []): array
    {
        return array_merge([
            'tanggal' => '2026-11-10',
            'kategori' => 'bahan_baku',
            'uraian' => 'Belanja bahan dapur fiktif',
            'nominal' => 500_000,
        ], $o);
    }

    public function test_store_pencairan_mewajibkan_field_utama_dan_menolak_format_salah(): void
    {
        $this->masukPenuh($this->akuntan);

        $this->postJson('/api/v1/keuangan/pencairan', [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['periode', 'sumber_dana', 'nominal', 'tanggal_cair']);

        $this->postJson('/api/v1/keuangan/pencairan', $this->pencairan([
            'periode' => '2026-00',
            'tanggal_cair' => '20-11-2026',
            'ai_draft_id' => 'bukan-uuid',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['periode', 'tanggal_cair', 'ai_draft_id']);

        $this->postJson('/api/v1/keuangan/pencairan', $this->pencairan([
            'periode' => '2026-1',
            'tanggal_cair' => '2026-11-21',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['periode', 'tanggal_cair']);
    }

    public function test_store_pencairan_batas_panjang_teks_sumber_dana_referensi_dan_catatan(): void
    {
        $this->masukPenuh($this->akuntan);

        $this->postJson('/api/v1/keuangan/pencairan', $this->pencairan([
            'sumber_dana' => str_repeat('a', 101),
            'no_referensi' => str_repeat('r', 51),
            'catatan' => str_repeat('c', 2001),
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['sumber_dana', 'no_referensi', 'catatan']);

        $this->postJson('/api/v1/keuangan/pencairan', $this->pencairan([
            'sumber_dana' => str_repeat('a', 100),
            'no_referensi' => str_repeat('r', 50),
            'catatan' => str_repeat('c', 2000),
        ]))->assertCreated();
    }

    public function test_update_pencairan_partial_diterima_dan_batas_tetap_berlaku(): void
    {
        $this->masukPenuh($this->akuntan);

        $id = $this->postJson('/api/v1/keuangan/pencairan', $this->pencairan())
            ->assertCreated()
            ->json('data.id');

        $this->putJson("/api/v1/keuangan/pencairan/{$id}", [
            'catatan' => 'Catatan pembaruan parsial',
        ])->assertOk()
            ->assertJsonPath('data.catatan', 'Catatan pembaruan parsial');

        $this->putJson("/api/v1/keuangan/pencairan/{$id}", [
            'sumber_dana' => str_repeat('a', 101),
            'tanggal_cair' => '2026-11-21',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['sumber_dana', 'tanggal_cair']);
    }

    public function test_store_pengeluaran_batas_uraian_format_tanggal_dan_ai_draft(): void
    {
        $this->masukPenuh($this->akuntan);

        $this->postJson('/api/v1/keuangan/pengeluaran', $this->pengeluaran([
            'uraian' => str_repeat('u', 256),
            'tanggal' => '10-11-2026',
            'ai_draft_id' => 'bukan-uuid',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['uraian', 'tanggal', 'ai_draft_id']);

        $this->postJson('/api/v1/keuangan/pengeluaran', $this->pengeluaran([
            'uraian' => str_repeat('u', 255),
        ]))->assertCreated();
    }

    public function test_store_pengeluaran_menolak_pemasok_dan_pencairan_terhapus_lunak(): void
    {
        $pemasok = Pemasok::factory()->create(['sppg_id' => $this->sppgA]);
        $pencairan = PencairanDana::factory()->create(['sppg_id' => $this->sppgA]);
        $pemasok->delete();
        $pencairan->delete();

        $this->masukPenuh($this->akuntan);

        $this->postJson('/api/v1/keuangan/pengeluaran', $this->pengeluaran([
            'pemasok_id' => $pemasok->id,
            'pencairan_dana_id' => $pencairan->id,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['pemasok_id', 'pencairan_dana_id']);
    }

    public function test_update_pengeluaran_mewajibkan_versi_minimal_satu(): void
    {
        $this->masukPenuh($this->akuntan);

        $id = $this->postJson('/api/v1/keuangan/pengeluaran', $this->pengeluaran())
            ->assertCreated()
            ->json('data.id');

        $this->putJson("/api/v1/keuangan/pengeluaran/{$id}", [
            'uraian' => 'Ubah tanpa versi',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('versi');

        $this->putJson("/api/v1/keuangan/pengeluaran/{$id}", [
            'versi' => 0,
            'uraian' => 'Ubah versi nol',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('versi');
    }
}
