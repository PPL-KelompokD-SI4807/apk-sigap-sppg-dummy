<?php

namespace Tests\Feature\Rbac;

use App\Enums\Role;
use App\Models\PengajuanMenu;
use App\Models\User;
use App\Policies\PengajuanMenuPolicy;
use Tests\TestCase;

/**
 * Pengajuan menu imutabel: tidak ada peran yang boleh membuat, mengubah, menghapus,
 * atau memulihkannya lewat Policy.
 */
class PengajuanMenuPolicyTest extends TestCase
{
    public function test_tidak_ada_peran_yang_boleh_mengubah_pengajuan_menu(): void
    {
        $policy = new PengajuanMenuPolicy;
        $model = new PengajuanMenu;

        foreach (Role::cases() as $peran) {
            $user = User::factory()->role($peran)->make();

            $this->assertFalse($policy->create($user), "{$peran->value} tidak boleh create");
            $this->assertFalse($policy->update($user, $model), "{$peran->value} tidak boleh update");
            $this->assertFalse($policy->delete($user, $model), "{$peran->value} tidak boleh delete");
            $this->assertFalse($policy->restore($user, $model), "{$peran->value} tidak boleh restore");
        }
    }
}
