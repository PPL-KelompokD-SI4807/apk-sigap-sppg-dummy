<?php

namespace Tests\Feature\Master;

use App\Enums\RelawanUnit;
use App\Enums\Role;
use App\Models\TitikLayanan;

class TitikLayananAksesTest extends MasterApiTestCase
{
    private function titik(int $sppgId, array $attrs = []): TitikLayanan
    {
        $this->forgetActor();

        return TitikLayanan::factory()->create(['sppg_id' => $sppgId] + $attrs);
    }

    public function test_investor_tidak_punya_akses_sama_sekali(): void
    {
        $titik = $this->titik($this->sppgA);
        $investor = $this->userOf(Role::Investor, $this->sppgA);

        $this->as($investor);
        $this->getJson('/api/v1/titik-layanan')->assertForbidden();
        $this->getJson("/api/v1/titik-layanan/{$titik->id}")->assertForbidden();
        $this->deleteJson("/api/v1/titik-layanan/{$titik->id}")->assertForbidden();

        $this->assertDatabaseHas('titik_layanans', ['id' => $titik->id, 'deleted_at' => null]);
    }

    public function test_relawan_distribusi_boleh_baca_tetapi_tidak_boleh_hapus(): void
    {
        $titik = $this->titik($this->sppgA);
        $relawan = $this->userOf(Role::Relawan, $this->sppgA, RelawanUnit::Distribusi);

        $this->as($relawan);
        $this->getJson("/api/v1/titik-layanan/{$titik->id}")->assertOk();
        $this->deleteJson("/api/v1/titik-layanan/{$titik->id}")->assertForbidden();
    }

    public function test_filter_sppg_tidak_membuka_data_sppg_lain_bagi_kepala(): void
    {
        $this->titik($this->sppgA, ['nama' => 'Milik A']);
        $this->titik($this->sppgB, ['nama' => 'Milik B']);

        $respons = $this->as($this->kepalaA)
            ->getJson('/api/v1/titik-layanan?sppg_id='.$this->sppgB)
            ->assertOk();

        $this->assertNotContains('Milik B', array_column($respons->json('data'), 'nama'));
    }

    public function test_titik_yang_dihapus_hilang_dari_daftar(): void
    {
        $hapus = $this->titik($this->sppgA, ['nama' => 'Akan Dihapus']);
        $this->titik($this->sppgA, ['nama' => 'Tetap Ada']);

        $this->as($this->kepalaA);
        $this->deleteJson("/api/v1/titik-layanan/{$hapus->id}")->assertNoContent();
        $this->getJson('/api/v1/titik-layanan')
            ->assertOk()
            ->assertJsonPath('meta.total', 1)
            ->assertJsonPath('data.0.nama', 'Tetap Ada');
    }

    public function test_admin_dapat_menghapus_titik_sppg_mana_pun(): void
    {
        $titik = $this->titik($this->sppgB);

        $this->as($this->admin)
            ->deleteJson("/api/v1/titik-layanan/{$titik->id}")
            ->assertNoContent();

        $this->assertSoftDeleted('titik_layanans', ['id' => $titik->id]);
    }
}
