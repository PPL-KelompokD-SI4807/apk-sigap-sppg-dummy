<?php

namespace Tests\Feature\Master;

use App\Enums\RelawanUnit;
use App\Enums\Role;
use App\Models\Sppg;

class SppgAksesTest extends MasterApiTestCase
{
    public function test_relawan_distribusi_hanya_membaca_sppg_sendiri(): void
    {
        $relawan = $this->userOf(Role::Relawan, $this->sppgA, RelawanUnit::Distribusi);

        $this->as($relawan);
        $this->getJson("/api/v1/sppg/{$this->sppgA}")->assertOk();
        $this->getJson("/api/v1/sppg/{$this->sppgB}")->assertNotFound();
        $this->patchJson("/api/v1/sppg/{$this->sppgA}", ['nama' => 'X'])->assertForbidden();
    }

    public function test_admin_dapat_mengubah_sppg_mana_pun(): void
    {
        $this->as($this->admin)
            ->patchJson("/api/v1/sppg/{$this->sppgB}", ['nama' => 'Dapur Baru B'])
            ->assertOk()
            ->assertJsonPath('data.nama', 'Dapur Baru B');

        $this->assertDatabaseHas('sppgs', ['id' => $this->sppgB, 'nama' => 'Dapur Baru B']);
    }

    public function test_perubahan_yang_ditolak_tidak_menyentuh_data(): void
    {
        $namaLama = Sppg::query()->findOrFail($this->sppgA)->nama;

        $this->as($this->ahliGiziA)
            ->patchJson("/api/v1/sppg/{$this->sppgA}", ['nama' => 'Diubah Ahli Gizi'])
            ->assertForbidden();

        $this->assertDatabaseHas('sppgs', ['id' => $this->sppgA, 'nama' => $namaLama]);
    }

    public function test_tanpa_token_tidak_dapat_mengubah_atau_menghapus(): void
    {
        $this->patchJson("/api/v1/sppg/{$this->sppgA}", ['nama' => 'X'])->assertUnauthorized();
        $this->deleteJson("/api/v1/sppg/{$this->sppgA}")->assertUnauthorized();

        $this->assertDatabaseHas('sppgs', ['id' => $this->sppgA, 'deleted_at' => null]);
    }

    public function test_sppg_terhapus_tidak_muncul_di_daftar_admin(): void
    {
        $kosong = $this->createSppg('SPPG Tutup');

        $this->as($this->admin);
        $this->deleteJson("/api/v1/sppg/{$kosong}")->assertNoContent();

        $respons = $this->getJson('/api/v1/sppg')->assertOk();

        $this->assertNotContains($kosong, array_column($respons->json('data'), 'id'));
    }
}
