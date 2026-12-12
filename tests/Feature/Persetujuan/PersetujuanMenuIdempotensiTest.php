<?php

namespace Tests\Feature\Persetujuan;

use App\Models\PengajuanMenu;
use Illuminate\Support\Str;

/** NFR-07: Idempotency-Key pada POST /menu-gizi/{id}/ajukan dan POST /persetujuan-menu/{id}/keputusan. */
class PersetujuanMenuIdempotensiTest extends PersetujuanTestCase
{
    public function test_ajukan_replay_kunci_dan_payload_sama_tidak_menggandakan(): void
    {
        $menu = $this->menuSiapAjukan();
        $kunci = (string) Str::uuid();
        $body = ['versi' => 1, 'catatan_pengaju' => 'Mohon ditinjau'];

        $this->sebagai($this->ahliGiziA);
        $a = $this->postJson("/api/v1/menu-gizi/{$menu->id}/ajukan", $body, ['Idempotency-Key' => $kunci])->assertCreated();
        $b = $this->postJson("/api/v1/menu-gizi/{$menu->id}/ajukan", $body, ['Idempotency-Key' => $kunci])
            ->assertCreated()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($a->json(), $b->json());
        $this->assertSame(1, PengajuanMenu::query()->withoutGlobalScopes()->where('menu_id', $menu->id)->count());
    }

    public function test_ajukan_validasi_kunci_dan_gagal_tidak_disimpan(): void
    {
        $menu = $this->menuSiapAjukan();
        $menuLain = $this->menuSiapAjukan();
        $kunci = (string) Str::uuid();

        $this->sebagai($this->ahliGiziA);
        $this->postJson("/api/v1/menu-gizi/{$menu->id}/ajukan", [], ['Idempotency-Key' => $kunci])->assertUnprocessable();
        $this->postJson("/api/v1/menu-gizi/{$menu->id}/ajukan", ['versi' => 1, 'catatan_pengaju' => 'Awal'], ['Idempotency-Key' => $kunci])->assertCreated();

        $this->postJson("/api/v1/menu-gizi/{$menu->id}/ajukan", ['versi' => 1, 'catatan_pengaju' => 'Ubah'], ['Idempotency-Key' => $kunci])
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');

        $this->postJson("/api/v1/menu-gizi/{$menuLain->id}/ajukan", ['versi' => 1], ['Idempotency-Key' => 'bukan-uuid'])
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');

        // Kunci sama pada menu berbeda tidak berbagi cache idempotensi.
        $this->postJson("/api/v1/menu-gizi/{$menuLain->id}/ajukan", ['versi' => 1], ['Idempotency-Key' => $kunci])
            ->assertCreated()->assertHeaderMissing('Idempotent-Replayed');
    }

    public function test_keputusan_replay_kunci_sama_dan_konflik_payload(): void
    {
        $menu = $this->menuSiapAjukan();
        $id = $this->ajukan($menu);
        $kunci = (string) Str::uuid();
        $body = ['keputusan' => 'disetujui', 'versi_menu' => 1];

        $this->sebagai($this->investorAB, $this->sppgA);
        $this->postJson("/api/v1/persetujuan-menu/{$id}/keputusan", ['keputusan' => 'disetujui'], ['Idempotency-Key' => $kunci])->assertUnprocessable();
        $a = $this->postJson("/api/v1/persetujuan-menu/{$id}/keputusan", $body, ['Idempotency-Key' => $kunci])->assertOk();
        $b = $this->postJson("/api/v1/persetujuan-menu/{$id}/keputusan", $body, ['Idempotency-Key' => $kunci])
            ->assertOk()->assertHeader('Idempotent-Replayed', 'true');

        $this->assertSame($a->json(), $b->json());
        $this->assertSame('disetujui', $this->menuSegar($menu)->status_persetujuan->value);
        $this->assertSame(1, $this->jumlahAudit('updated', PengajuanMenu::class, $id));

        $this->postJson("/api/v1/persetujuan-menu/{$id}/keputusan", ['keputusan' => 'ditolak', 'catatan' => 'Batal', 'versi_menu' => 1], ['Idempotency-Key' => $kunci])
            ->assertUnprocessable()->assertJsonValidationErrors('Idempotency-Key');
    }
}
