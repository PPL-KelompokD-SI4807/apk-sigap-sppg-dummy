<?php

namespace Tests\Feature\GrupB;

use App\Enums\Role;
use App\Models\JadwalDistribusi;
use App\Models\JadwalProduksi;
use App\Models\Pengemudi;
use App\Models\TitikLayanan;

/**
 * Aturan jadwal distribusi yang belum dijaga tes lain: penguncian kolom perencanaan setelah berangkat,
 * titik layanan nonaktif, dan SIM kedaluwarsa pada pengemudi yang sudah terpasang.
 */
class JadwalDistribusiAturanTest extends GrupBTestCase
{
    private JadwalProduksi $produksi;

    private TitikLayanan $titik;

    protected function setUp(): void
    {
        parent::setUp();
        $this->produksi = JadwalProduksi::factory()->create(['sppg_id' => $this->sppgA->id, 'target_porsi' => 1000, 'tanggal_produksi' => now()->addDay()->toDateString()]);
        $this->titik = TitikLayanan::factory()->create(['sppg_id' => $this->sppgA->id]);
    }

    private function payload(array $override = []): array
    {
        return array_merge([
            'jadwal_produksi_id' => $this->produksi->id, 'titik_layanan_id' => $this->titik->id,
            'jam_berangkat' => '08:00', 'jam_rencana_tiba' => '08:45', 'jumlah_porsi' => 300,
        ], $override);
    }

    private function dist(array $attrs = []): JadwalDistribusi
    {
        return JadwalDistribusi::factory()->create(array_merge([
            'sppg_id' => $this->sppgA->id, 'jadwal_produksi_id' => $this->produksi->id, 'titik_layanan_id' => $this->titik->id, 'jumlah_porsi' => 100,
        ], $attrs));
    }

    public function test_kolom_perencanaan_terkunci_setelah_berangkat_tetapi_catatan_masih_boleh_diubah(): void
    {
        $d = $this->dist(['status' => 'berangkat', 'jam_berangkat' => '08:00', 'jam_rencana_tiba' => '08:45']);
        $this->login(Role::KepalaSppg);
        $url = "/api/v1/jadwal/distribusi/{$d->id}";

        $this->patchJson($url, ['jumlah_porsi' => 150])->assertUnprocessable()->assertJsonValidationErrors(['jumlah_porsi']);
        $this->patchJson($url, ['jam_berangkat' => '09:00', 'jam_rencana_tiba' => '09:45'])->assertUnprocessable()->assertJsonValidationErrors(['jam_berangkat']);
        $this->patchJson($url, ['catatan' => 'Macet di tol'])->assertOk()->assertJsonPath('data.catatan', 'Macet di tol');
        $this->assertEquals(100, $d->fresh()->jumlah_porsi);
    }

    public function test_titik_layanan_nonaktif_ditolak_tetapi_jadwal_lama_boleh_tetap_memakainya(): void
    {
        $nonaktif = TitikLayanan::factory()->create(['sppg_id' => $this->sppgA->id, 'is_active' => false]);
        $terpasang = $this->dist(['titik_layanan_id' => $nonaktif->id]);
        $lain = $this->dist();
        $this->login(Role::KepalaSppg);

        $this->postJson('/api/v1/jadwal/distribusi', $this->payload(['titik_layanan_id' => $nonaktif->id, 'jumlah_porsi' => 100]))
            ->assertUnprocessable()->assertJsonValidationErrors(['titik_layanan_id']);
        $this->patchJson("/api/v1/jadwal/distribusi/{$lain->id}", ['titik_layanan_id' => $nonaktif->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['titik_layanan_id']);

        // Jadwal yang sudah memakai titik itu tetap bisa diubah selama titiknya tidak diganti.
        $this->patchJson("/api/v1/jadwal/distribusi/{$terpasang->id}", ['jumlah_porsi' => 120])->assertOk();
    }

    public function test_pengemudi_terpasang_tidak_diblokir_sim_kedaluwarsa_saat_jadwal_diubah(): void
    {
        $sopir = Pengemudi::factory()->create(['sppg_id' => $this->sppgA->id, 'sim_berlaku_hingga' => now()->subDay()->toDateString()]);
        $terpasang = $this->dist(['pengemudi_id' => $sopir->id, 'jam_berangkat' => '08:00', 'jam_rencana_tiba' => '08:45']);
        $lain = $this->dist(['jam_berangkat' => '12:00', 'jam_rencana_tiba' => '12:45']);
        $this->login(Role::KepalaSppg);

        $this->patchJson("/api/v1/jadwal/distribusi/{$terpasang->id}", ['jumlah_porsi' => 120])->assertOk();
        $this->patchJson("/api/v1/jadwal/distribusi/{$lain->id}", ['pengemudi_id' => $sopir->id])
            ->assertUnprocessable()->assertJsonValidationErrors(['pengemudi_id']);
    }
}
