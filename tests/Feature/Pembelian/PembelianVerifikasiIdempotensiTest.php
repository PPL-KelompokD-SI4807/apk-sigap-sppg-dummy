<?php

namespace Tests\Feature\Pembelian;

use App\Models\Pengeluaran;
use Illuminate\Support\Str;

/** NFR-07: Idempotency-Key pada POST /pembelian-bahan/{id}/verifikasi. */
class PembelianVerifikasiIdempotensiTest extends PembelianTestCase
{
    public function test_verifikasi_replay_kunci_dan_payload_sama_tidak_menggandakan_pengeluaran(): void
    {
        $id = $this->catatPembelian();
        $kunci = (string) Str::uuid();
        $body = ['keputusan' => 'disetujui', 'versi' => 1];

        $this->sebagai($this->akuntanA);
        $a = $this->postJson("/api/v1/pembelian-bahan/{$id}/verifikasi", $body, ['Idempotency-Key' => $kunci])->assertOk();
        $b = $this->postJson("/api/v1/pembelian-bahan/{$id}/verifikasi", $body, ['Idempotency-Key' => $kunci])
            ->assertOk()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($a->json(), $b->json());
        $this->assertSame('terverifikasi', $this->pembelianRaw($id)->status->value);
        $this->assertSame(1, Pengeluaran::query()->withoutGlobalScopes()->count());
    }

    public function test_verifikasi_kunci_sama_payload_beda_422_dan_kunci_bukan_uuid_422(): void
    {
        $id = $this->catatPembelian();
        $kunci = (string) Str::uuid();

        $this->sebagai($this->akuntanA);
        $this->postJson("/api/v1/pembelian-bahan/{$id}/verifikasi", ['keputusan' => 'disetujui', 'versi' => 1], ['Idempotency-Key' => $kunci])->assertOk();
        $this->postJson("/api/v1/pembelian-bahan/{$id}/verifikasi", ['keputusan' => 'ditolak', 'alasan' => 'Harga tidak wajar', 'versi' => 1], ['Idempotency-Key' => $kunci])
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');

        $this->assertSame('terverifikasi', $this->pembelianRaw($id)->status->value);
        $this->assertSame(1, Pengeluaran::query()->withoutGlobalScopes()->count());

        $idLain = $this->catatPembelian();
        $this->sebagai($this->akuntanA);
        $this->postJson("/api/v1/pembelian-bahan/{$idLain}/verifikasi", ['keputusan' => 'disetujui', 'versi' => 1], ['Idempotency-Key' => 'bukan-uuid'])
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');
    }

    public function test_verifikasi_respons_gagal_tidak_disimpan_dan_tanpa_hak_tetap_403(): void
    {
        $id = $this->catatPembelian();
        $kunci = (string) Str::uuid();

        $this->sebagai($this->akuntanA);
        $this->postJson("/api/v1/pembelian-bahan/{$id}/verifikasi", ['keputusan' => 'ditolak', 'versi' => 1], ['Idempotency-Key' => $kunci])->assertUnprocessable();
        $this->postJson("/api/v1/pembelian-bahan/{$id}/verifikasi", ['keputusan' => 'ditolak', 'alasan' => 'Nota buram sekali', 'versi' => 1], ['Idempotency-Key' => $kunci])
            ->assertOk()->assertJsonPath('data.status', 'ditolak');

        $idBaru = $this->catatPembelian();
        $kunciTolak = (string) Str::uuid();
        $this->sebagai($this->stafGudangA);
        $this->postJson("/api/v1/pembelian-bahan/{$idBaru}/verifikasi", ['keputusan' => 'disetujui', 'versi' => 1], ['Idempotency-Key' => $kunciTolak])->assertForbidden();
        $this->postJson("/api/v1/pembelian-bahan/{$idBaru}/verifikasi", ['keputusan' => 'disetujui', 'versi' => 1], ['Idempotency-Key' => $kunciTolak])
            ->assertForbidden()->assertHeaderMissing('Idempotent-Replayed');
    }
}
