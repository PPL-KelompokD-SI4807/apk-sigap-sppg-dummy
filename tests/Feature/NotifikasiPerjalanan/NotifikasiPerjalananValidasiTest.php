<?php

namespace Tests\Feature\NotifikasiPerjalanan;

use App\Enums\Role;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\Queue;
use Tests\Support\SkenarioOperasional;
use Tests\TestCase;

class NotifikasiPerjalananValidasiTest extends TestCase
{
    use RefreshDatabase, SkenarioOperasional;

    private const URL = '/api/v1/notifikasi-perjalanan';

    private int $sppgA;

    private int $sppgB;

    protected function setUp(): void
    {
        parent::setUp();
        Queue::fake(); // pesan Telegram tidak benar-benar dikirim
        $this->sppgA = $this->createSppg('SPPG A');
        $this->sppgB = $this->createSppg('SPPG B');
        Carbon::setTestNow(Carbon::parse('2026-11-02 08:00:00', 'Asia/Jakarta'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();
        parent::tearDown();
    }

    /** Siapkan jadwal di SPPG A lalu login sebagai kepalanya. */
    private function siapkan(): int
    {
        $kepala = $this->pengguna(Role::KepalaSppg, $this->sppgA);
        $jadwal = $this->jadwalSiap($this->sppgA);
        $this->masukPenuh($kepala);

        return $jadwal->id;
    }

    /** Picu perjalanan baru dan kembalikan id-nya. */
    private function berangkat(): int
    {
        return $this->postJson(self::URL, ['jadwal_distribusi_id' => $this->siapkan()])
            ->assertCreated()
            ->json('data.id');
    }

    public function test_estimasi_di_luar_batas_ditolak(): void
    {
        $jadwal = $this->siapkan();

        foreach ([0, 721] as $menit) {
            $this->postJson(self::URL, ['jadwal_distribusi_id' => $jadwal, 'estimasi_menit' => $menit])
                ->assertUnprocessable()
                ->assertJsonValidationErrors(['estimasi_menit']);
        }

        $this->assertDatabaseCount('notifikasi_perjalanans', 0);
    }

    public function test_waktu_berangkat_terlalu_jauh_di_depan_ditolak(): void
    {
        $this->postJson(self::URL, [
            'jadwal_distribusi_id' => $this->siapkan(),
            'waktu_berangkat' => '2026-11-02T08:31:00+07:00',
        ])->assertUnprocessable()->assertJsonValidationErrors(['waktu_berangkat']);
    }

    public function test_jadwal_milik_sppg_lain_ditolak(): void
    {
        $jadwalB = $this->jadwalSiap($this->sppgB);
        $this->siapkan();

        $this->postJson(self::URL, ['jadwal_distribusi_id' => $jadwalB->id])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jadwal_distribusi_id']);
    }

    public function test_status_tidak_boleh_loncat_dari_berangkat_ke_tiba(): void
    {
        $id = $this->berangkat();

        $this->postJson(self::URL."/{$id}/status", ['status' => 'tiba'])->assertUnprocessable();

        $this->assertDatabaseHas('notifikasi_perjalanans', ['id' => $id, 'status_perjalanan' => 'berangkat']);
    }

    public function test_perjalanan_yang_dibatalkan_tidak_bisa_dilanjutkan(): void
    {
        $id = $this->berangkat();

        $this->postJson(self::URL."/{$id}/status", ['status' => 'dibatalkan', 'alasan' => 'Ban bocor'])->assertOk();
        $this->postJson(self::URL."/{$id}/status", ['status' => 'dalam_perjalanan'])->assertUnprocessable();

        $this->assertDatabaseHas('notifikasi_perjalanans', ['id' => $id, 'status_perjalanan' => 'dibatalkan']);
    }
}
