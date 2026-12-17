<?php

namespace Tests\Feature\GrupB;

use App\Enums\RelawanUnit;
use App\Enums\Role;
use App\Models\JadwalProduksi;
use App\Models\Sppg;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

/**
 * Dasar tes modul PBI 6, 8, 9, 10, 11: dua SPPG, pembuat pengguna per peran, login Sanctum.
 * Buat seluruh fixture SEBELUM login (BelongsToSppg memaksa sppg_id = SPPG pengguna login).
 */
abstract class GrupBTestCase extends TestCase
{
    use RefreshDatabase;

    protected Sppg $sppgA;

    protected Sppg $sppgB;

    protected function setUp(): void
    {
        parent::setUp();
        $this->sppgA = Sppg::factory()->create(['kapasitas_porsi_harian' => 3000]);
        $this->sppgB = Sppg::factory()->create(['kapasitas_porsi_harian' => 3000]);
    }

    /** Jadwal produksi hari ini di SPPG A (target 1000 porsi); $attrs menimpa nilai bawaan. */
    protected function jadwal(array $attrs = []): JadwalProduksi
    {
        return JadwalProduksi::factory()->create(array_merge(['sppg_id' => $this->sppgA->id, 'target_porsi' => 1000, 'tanggal_produksi' => now()->toDateString()], $attrs));
    }

    /** Payload menu gizi sah yang sama untuk tes CRUD dan validasi menu. */
    protected function payloadMenu(array $override = []): array
    {
        return array_merge([
            'nama_menu' => 'Nasi Ayam Sayur Bayam', 'kelompok_sasaran' => 'siswa', 'tanggal_sajian' => '2026-11-02',
            'siklus' => 'Siklus 1', 'energi_kkal' => 620, 'protein_g' => 22, 'lemak_g' => 18, 'karbohidrat_g' => 90, 'serat_g' => 7,
        ], $override);
    }

    protected function user(Role $role, ?Sppg $sppg = null, ?RelawanUnit $unit = null): User
    {
        return User::factory()->role($role, $unit)->create([
            'sppg_id' => $role === Role::Admin ? null : ($sppg ?? $this->sppgA)->id,
        ]);
    }

    protected function login(Role $role, ?Sppg $sppg = null, ?RelawanUnit $unit = null): User
    {
        $user = $this->user($role, $sppg, $unit);
        $this->masukPenuh($user);

        return $user;
    }
}
