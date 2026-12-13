<?php

namespace Tests\Feature\Master;

use App\Models\Sppg;
use Illuminate\Testing\TestResponse;

class SppgValidasiTest extends MasterApiTestCase
{
    private function ubah(array $data): TestResponse
    {
        return $this->as($this->kepalaA)->patchJson("/api/v1/sppg/{$this->sppgA}", $data);
    }

    public function test_identitas_bgn_dan_rekening_yang_valid_tersimpan(): void
    {
        $this->ubah([
            'id_sppg_bgn' => 'BGN/32.01-A_1',
            'no_va' => '8808 1234-5678',
            'nama_ketua_yayasan' => 'Ibu Contoh',
        ])->assertOk();

        $this->assertDatabaseHas('sppgs', [
            'id' => $this->sppgA,
            'id_sppg_bgn' => 'BGN/32.01-A_1',
            'no_va' => '8808 1234-5678',
            'nama_ketua_yayasan' => 'Ibu Contoh',
        ]);
    }

    public function test_format_identitas_yang_salah_ditolak(): void
    {
        $this->ubah([
            'id_sppg_bgn' => 'ID BERSPASI!',
            'no_va' => 'VA-123',
            'nama_ketua_yayasan' => 'Contoh 1234567890',
        ])->assertUnprocessable()
            ->assertJsonValidationErrors(['id_sppg_bgn', 'no_va', 'nama_ketua_yayasan']);
    }

    public function test_pengaturan_anggaran_di_luar_batas_ditolak(): void
    {
        $this->ubah([
            'acuan_bahan_baku_kecil' => 0,
            'acuan_bahan_baku_lainnya' => 1000001,
            'insentif_fasilitas_per_hari' => -1,
            'insentif_fasilitas_maks_hari_minggu' => 8,
        ])->assertUnprocessable()->assertJsonValidationErrors([
            'acuan_bahan_baku_kecil',
            'acuan_bahan_baku_lainnya',
            'insentif_fasilitas_per_hari',
            'insentif_fasilitas_maks_hari_minggu',
        ]);
    }

    public function test_pengaturan_anggaran_kosong_memakai_nilai_bawaan(): void
    {
        $this->as($this->kepalaA)->getJson("/api/v1/sppg/{$this->sppgA}")
            ->assertOk()
            ->assertJsonPath('data.pengaturan_anggaran.acuan_bahan_baku_kecil', Sppg::ACUAN_KECIL_BAWAAN)
            ->assertJsonPath('data.pengaturan_anggaran.insentif_fasilitas_maks_hari_minggu', Sppg::MAKS_HARI_MINGGU_BAWAAN);
    }

    public function test_data_keuangan_disembunyikan_dari_relawan(): void
    {
        $this->ubah(['no_va' => '88081234'])->assertOk();

        $this->as($this->relawanA)->getJson("/api/v1/sppg/{$this->sppgA}")
            ->assertOk()
            ->assertJsonMissingPath('data.no_va')
            ->assertJsonMissingPath('data.pengaturan_anggaran');
    }

    public function test_pencarian_menurut_kode_alamat_dan_yayasan(): void
    {
        Sppg::query()->whereKey($this->sppgB)->update([
            'kode' => 'KODE-UNIK-7',
            'alamat' => 'Jl. Kamboja',
            'mitra_yayasan' => 'Yayasan Cendana',
        ]);

        $this->as($this->admin);

        foreach (['KODE-UNIK', 'Kamboja', 'Cendana'] as $kata) {
            $this->getJson('/api/v1/sppg?q='.$kata)
                ->assertOk()
                ->assertJsonPath('meta.total', 1)
                ->assertJsonPath('data.0.id', $this->sppgB);
        }
    }
}
