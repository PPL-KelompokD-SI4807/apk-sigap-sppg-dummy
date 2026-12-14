<?php

namespace Tests\Feature\Rbac;

use App\Enums\Role;
use App\Models\Lampiran;
use App\Models\User;
use App\Policies\LampiranPolicy;
use Tests\TestCase;

/**
 * Lampiran tidak dapat diubah/dihapus lewat API (jejak audit); lampiran yang belum terikat
 * ke record induk hanya dapat dilihat pengunggahnya.
 */
class LampiranPolicyTest extends TestCase
{
    public function test_tidak_ada_peran_yang_boleh_viewany_update_atau_delete_lampiran(): void
    {
        $policy = app(LampiranPolicy::class);
        $lampiran = new Lampiran;

        foreach (Role::cases() as $peran) {
            $user = User::factory()->role($peran)->make();

            $this->assertFalse($policy->viewAny($user), "{$peran->value} tidak boleh viewAny");
            $this->assertFalse($policy->update($user, $lampiran), "{$peran->value} tidak boleh update");
            $this->assertFalse($policy->delete($user, $lampiran), "{$peran->value} tidak boleh delete");
        }
    }

    public function test_lampiran_belum_terikat_hanya_dapat_dilihat_pengunggahnya(): void
    {
        $policy = app(LampiranPolicy::class);
        $pengunggah = User::factory()->role(Role::StafGudang)->make(['id' => 101]);
        $lain = User::factory()->role(Role::Admin)->make(['id' => 102]);

        $lampiran = (new Lampiran)->forceFill(['lampiranable_type' => null, 'uploaded_by' => 101]);
        $tanpaPengunggah = (new Lampiran)->forceFill(['lampiranable_type' => null, 'uploaded_by' => null]);

        $this->assertTrue($policy->view($pengunggah, $lampiran));
        $this->assertFalse($policy->view($lain, $lampiran));
        $this->assertFalse($policy->view($pengunggah, $tanpaPengunggah));
    }
}
