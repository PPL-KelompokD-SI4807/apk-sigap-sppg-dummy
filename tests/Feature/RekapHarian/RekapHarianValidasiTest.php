<?php

namespace Tests\Feature\RekapHarian;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\Support\SkenarioOperasional;
use Tests\TestCase;

class RekapHarianValidasiTest extends TestCase
{
    use RefreshDatabase, SkenarioOperasional;

    private const HARI = '2026-11-02';

    private int $sppgA;

    protected function setUp(): void
    {
        parent::setUp();
        Carbon::setTestNow(Carbon::parse(self::HARI.' 17:00:00', 'Asia/Jakarta'));
        $this->sppgA = $this->createSppg('SPPG A');
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    public function test_format_tanggal_salah_ditolak_422(): void
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $this->masukPenuh($kepala);

        $this->postJson('/api/v1/rekap-harian', ['tanggal' => '02-11-2026'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tanggal');

        $this->postJson('/api/v1/rekap-harian', ['tanggal' => 'bukan-tanggal'])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('tanggal');
    }

    public function test_batas_catatan_1000_diterima_dan_1001_ditolak_saat_store(): void
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $this->masukPenuh($kepala);

        $this->postJson('/api/v1/rekap-harian', [
            'tanggal' => self::HARI,
            'catatan' => str_repeat('a', 1000),
        ])->assertSuccessful();

        $this->postJson('/api/v1/rekap-harian', [
            'tanggal' => self::HARI,
            'catatan' => str_repeat('a', 1001),
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('catatan');
    }

    public function test_kirim_dan_ai_draft_tidak_valid_ditolak_saat_store(): void
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $this->masukPenuh($kepala);

        $this->postJson('/api/v1/rekap-harian', [
            'kirim' => 'bukan_boolean',
            'ai_draft_id' => 'bukan-uuid',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['kirim', 'ai_draft_id']);

        $this->postJson('/api/v1/rekap-harian', [
            'ai_draft_id' => '00000000-0000-0000-0000-000000000000',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors('ai_draft_id');
    }

    public function test_update_mewajibkan_key_catatan_hadir_dan_menolak_lebih_dari_1000(): void
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $this->masukPenuh($kepala);

        $rekapId = $this->postJson('/api/v1/rekap-harian', [
            'tanggal' => self::HARI,
            'catatan' => 'Catatan awal',
        ])->assertSuccessful()->json('data.id');

        $this->patchJson("/api/v1/rekap-harian/{$rekapId}", [])
            ->assertUnprocessable()
            ->assertJsonValidationErrors('catatan');

        $this->patchJson("/api/v1/rekap-harian/{$rekapId}", [
            'catatan' => str_repeat('b', 1001),
            'ai_draft_id' => 'bukan-uuid',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['catatan', 'ai_draft_id']);

        $this->patchJson("/api/v1/rekap-harian/{$rekapId}", [
            'catatan' => str_repeat('b', 1000),
        ])->assertOk();

        $this->patchJson("/api/v1/rekap-harian/{$rekapId}", [
            'catatan' => null,
        ])->assertOk()
            ->assertJsonPath('data.catatan', null);
    }
}
