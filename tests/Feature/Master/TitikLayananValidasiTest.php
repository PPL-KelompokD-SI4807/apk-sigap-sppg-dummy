<?php

namespace Tests\Feature\Master;

use App\Models\TitikLayanan;

class TitikLayananValidasiTest extends MasterApiTestCase
{
    /** @return array<string, mixed> */
    private function payload(array $override = []): array
    {
        return array_merge([
            'nama' => 'PAUD Melati Fiktif',
            'jenis' => 'paud',
            'alamat' => 'Jl. Contoh No. 1',
            'jarak_km' => 2,
            'jumlah_sasaran' => 50,
            'pic_nama' => 'Bu Sari',
        ], $override);
    }

    private function titik(array $attrs = []): TitikLayanan
    {
        $this->forgetActor();

        return TitikLayanan::factory()->create(['sppg_id' => $this->sppgA] + $attrs);
    }

    public function test_jarak_dan_sasaran_menerima_nilai_batas(): void
    {
        $this->as($this->kepalaA);

        $this->postJson('/api/v1/titik-layanan', $this->payload(['jarak_km' => 0, 'jumlah_sasaran' => 0]))
            ->assertCreated();
        $this->postJson('/api/v1/titik-layanan', $this->payload(['jarak_km' => 9999.99, 'jumlah_sasaran' => 100000]))
            ->assertCreated()
            ->assertJsonPath('data.jarak_km', '9999.99');
    }

    public function test_jarak_dan_sasaran_di_atas_batas_ditolak(): void
    {
        $this->as($this->kepalaA)
            ->postJson('/api/v1/titik-layanan', $this->payload(['jarak_km' => 10000, 'jumlah_sasaran' => 100001]))
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['jarak_km', 'jumlah_sasaran']);
    }

    public function test_ubah_dengan_data_tidak_valid_ditolak_dan_data_tetap(): void
    {
        $titik = $this->titik(['nama' => 'Nama Lama']);

        $this->as($this->kepalaA)
            ->patchJson("/api/v1/titik-layanan/{$titik->id}", ['nama' => '', 'jarak_km' => -1])
            ->assertUnprocessable()
            ->assertJsonValidationErrors(['nama', 'jarak_km']);

        $this->assertDatabaseHas('titik_layanans', ['id' => $titik->id, 'nama' => 'Nama Lama']);
    }

    public function test_pencarian_menurut_alamat_dan_nama_pic(): void
    {
        $this->titik(['nama' => 'Titik Satu', 'alamat' => 'Jl. Anggrek', 'pic_nama' => 'Pak Budi']);
        $this->titik(['nama' => 'Titik Dua', 'alamat' => 'Jl. Mawar', 'pic_nama' => 'Bu Rina']);

        $this->as($this->kepalaA);
        $this->getJson('/api/v1/titik-layanan?q=Anggrek')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.nama', 'Titik Satu');
        $this->getJson('/api/v1/titik-layanan?q=Rina')
            ->assertOk()->assertJsonPath('meta.total', 1)->assertJsonPath('data.0.nama', 'Titik Dua');
    }

    public function test_daftar_diurutkan_menurut_nama(): void
    {
        $this->titik(['nama' => 'Posyandu C']);
        $this->titik(['nama' => 'Posyandu A']);
        $this->titik(['nama' => 'Posyandu B']);

        $this->as($this->kepalaA)->getJson('/api/v1/titik-layanan')
            ->assertOk()
            ->assertJsonPath('data.0.nama', 'Posyandu A')
            ->assertJsonPath('data.1.nama', 'Posyandu B')
            ->assertJsonPath('data.2.nama', 'Posyandu C');
    }
}
