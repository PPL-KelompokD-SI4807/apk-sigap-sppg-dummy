<?php

namespace Tests\Feature\NotifikasiPerjalanan;

use App\Enums\Role;
use App\Enums\StatusJadwalDistribusi;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SkenarioOperasional;
use Tests\TestCase;

class PratinjauPerjalananTest extends TestCase
{
    use RefreshDatabase, SkenarioOperasional;

    private const URL = '/api/v1/notifikasi-perjalanan';

    private int $sppgA;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // tidak ada pesan Telegram yang benar-benar dikirim
        $this->sppgA = $this->createSppg('SPPG A');
    }

    public function test_pratinjau_menyebut_nama_titik_dan_ditujukan_ke_pic(): void
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $jadwal = $this->jadwalSiap($this->sppgA, ['nama' => 'SDN Melati', 'pic_telegram_chat_id' => 900000555]);
        $this->masukPenuh($kepala);

        $respons = $this->postJson(self::URL.'/pratinjau', ['jadwal_distribusi_id' => $jadwal->id])
            ->assertOk();

        $this->assertStringContainsString('SDN Melati', $respons->json('data.pesan'));
        $this->assertNotSame('kepala_sppg', $respons->json('data.penerima'));
    }

    public function test_pratinjau_jadwal_belum_siap_ditolak(): void
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $jadwal = $this->jadwalSiap($this->sppgA, [], ['status' => StatusJadwalDistribusi::Menunggu]);
        $this->masukPenuh($kepala);

        $this->postJson(self::URL.'/pratinjau', ['jadwal_distribusi_id' => $jadwal->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jadwal_distribusi_id']);
    }

    public function test_perjalanan_yang_tidak_ada_menghasilkan_404(): void
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $this->masukPenuh($kepala);

        $this->postJson(self::URL.'/999999/status', ['status' => 'dalam_perjalanan'])
            ->assertNotFound();
    }

    public function test_tanpa_login_tidak_dapat_memicu_notifikasi(): void
    {
        $this->postJson(self::URL, ['jadwal_distribusi_id' => 1])->assertUnauthorized();
        $this->postJson(self::URL.'/pratinjau', ['jadwal_distribusi_id' => 1])->assertUnauthorized();

        $this->assertDatabaseCount('notifikasi_perjalanans', 0);
    }
}
