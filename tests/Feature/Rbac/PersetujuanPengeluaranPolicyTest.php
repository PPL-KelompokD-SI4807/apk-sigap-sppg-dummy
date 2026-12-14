<?php

namespace Tests\Feature\Rbac;

use App\Enums\Role;
use App\Models\PersetujuanPengeluaran;
use App\Models\User;
use App\Policies\PersetujuanPengeluaranPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Riwayat persetujuan pengeluaran bersifat imutabel: tidak ada peran yang boleh
 * membuat, mengubah, menghapus, atau memulihkannya lewat Policy.
 */
class PersetujuanPengeluaranPolicyTest extends TestCase
{
    public function test_policy_terdaftar_untuk_model_riwayat_persetujuan(): void
    {
        $this->assertInstanceOf(
            PersetujuanPengeluaranPolicy::class,
            Gate::getPolicyFor(PersetujuanPengeluaran::class),
        );
    }

    public function test_tidak_ada_peran_yang_boleh_mengubah_riwayat_persetujuan(): void
    {
        $policy = new PersetujuanPengeluaranPolicy;
        $model = new PersetujuanPengeluaran;

        foreach (Role::cases() as $peran) {
            $user = User::factory()->role($peran)->make();

            $this->assertFalse($policy->create($user), "{$peran->value} tidak boleh create");
            $this->assertFalse($policy->update($user, $model), "{$peran->value} tidak boleh update");
            $this->assertFalse($policy->delete($user, $model), "{$peran->value} tidak boleh delete");
            $this->assertFalse($policy->restore($user, $model), "{$peran->value} tidak boleh restore");
        }
    }
}
