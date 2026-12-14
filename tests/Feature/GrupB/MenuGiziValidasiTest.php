<?php

namespace Tests\Feature\GrupB;

use App\Enums\Role;
use App\Models\BahanBaku;
use Illuminate\Support\Str;

class MenuGiziValidasiTest extends GrupBTestCase
{
    private function payload(array $override = []): array
    {
        return array_merge([
            'nama_menu' => 'Nasi Ayam Sayur Bayam',
            'kelompok_sasaran' => 'siswa',
            'tanggal_sajian' => '2026-11-02',
            'siklus' => 'Siklus 1',
            'energi_kkal' => 620,
            'protein_g' => 22,
            'lemak_g' => 18,
            'karbohidrat_g' => 90,
            'serat_g' => 7,
        ], $override);
    }

    private function standarPayload(array $override = []): array
    {
        return array_merge([
            'kelompok_sasaran' => 'siswa',
            'energi_min' => 500,
            'energi_max' => 700,
            'protein_min' => 15,
            'protein_max' => 30,
            'lemak_min' => 10,
            'lemak_max' => 25,
            'karbohidrat_min' => 60,
            'karbohidrat_max' => 110,
            'serat_min' => 5,
            'serat_max' => 12,
        ], $override);
    }

    public function test_batas_panjang_teks_format_tanggal_dan_ai_draft_menu(): void
    {
        $this->login(Role::AhliGizi);

        $this->postJson('/api/v1/menu-gizi', $this->payload([
            'nama_menu' => str_repeat('m', 256),
            'siklus' => str_repeat('s', 51),
            'catatan' => str_repeat('c', 2001),
            'tanggal_sajian' => '02-11-2026',
            'ai_draft_id' => 'bukan-uuid',
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['nama_menu', 'siklus', 'catatan', 'tanggal_sajian', 'ai_draft_id']);

        $this->postJson('/api/v1/menu-gizi', $this->payload([
            'ai_draft_id' => (string) Str::uuid(),
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('ai_draft_id');

        $this->postJson('/api/v1/menu-gizi', $this->payload([
            'nama_menu' => str_repeat('m', 255),
            'siklus' => str_repeat('s', 50),
            'catatan' => str_repeat('c', 2000),
        ]))->assertCreated();
    }

    public function test_batas_maksimum_nilai_gizi_dan_gram_per_porsi(): void
    {
        $bahan = BahanBaku::factory()->create(['sppg_id' => $this->sppgA->id]);
        $this->login(Role::AhliGizi);

        $this->postJson('/api/v1/menu-gizi', $this->payload([
            'energi_kkal' => 100000,
            'protein_g' => 100000,
            'lemak_g' => 100000,
            'karbohidrat_g' => 100000,
            'serat_g' => 100000,
            'bahan' => [['bahan_baku_id' => $bahan->id, 'gram_per_porsi' => 100001]],
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors([
                'energi_kkal',
                'protein_g',
                'lemak_g',
                'karbohidrat_g',
                'serat_g',
                'bahan.0.gram_per_porsi',
            ]);

        $this->postJson('/api/v1/menu-gizi', $this->payload([
            'energi_kkal' => 99999,
            'protein_g' => 99999,
            'lemak_g' => 99999,
            'karbohidrat_g' => 99999,
            'serat_g' => 99999,
            'bahan' => [['bahan_baku_id' => $bahan->id, 'gram_per_porsi' => 100000]],
        ]))->assertCreated();
    }

    public function test_bahan_terhapus_lunak_dan_komposisi_melebihi_50_ditolak(): void
    {
        $terhapus = BahanBaku::factory()->create(['sppg_id' => $this->sppgA->id]);
        $terhapus->delete();

        $daftarBahan = BahanBaku::factory()->count(51)->create(['sppg_id' => $this->sppgA->id]);
        $this->login(Role::AhliGizi);

        $this->postJson('/api/v1/menu-gizi', $this->payload([
            'bahan' => [['bahan_baku_id' => $terhapus->id, 'gram_per_porsi' => 50]],
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('bahan.0.bahan_baku_id');

        $komposisi = $daftarBahan->map(fn (BahanBaku $b) => [
            'bahan_baku_id' => $b->id,
            'gram_per_porsi' => 10,
        ])->all();

        $this->postJson('/api/v1/menu-gizi', $this->payload([
            'bahan' => $komposisi,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors('bahan');
    }

    public function test_standar_gizi_menolak_maksimum_lebih_kecil_dari_minimum_dan_batas_atas(): void
    {
        $this->login(Role::AhliGizi);

        $this->postJson('/api/v1/menu-gizi/standar-gizi', $this->standarPayload([
            'protein_min' => 25,
            'protein_max' => 10,
            'lemak_min' => 20,
            'lemak_max' => 5,
            'karbohidrat_min' => 80,
            'karbohidrat_max' => 40,
            'serat_min' => 10,
            'serat_max' => 2,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['protein_max', 'lemak_max', 'karbohidrat_max', 'serat_max']);

        $this->postJson('/api/v1/menu-gizi/standar-gizi', $this->standarPayload([
            'energi_max' => 100000,
            'protein_min' => -1,
        ]))->assertUnprocessable()
            ->assertJsonValidationErrors(['energi_max', 'protein_min']);
    }
}
