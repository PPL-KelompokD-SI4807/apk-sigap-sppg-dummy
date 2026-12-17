<?php

namespace Tests\Feature\Rbac;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;

/** Aserti bersama untuk policy riwayat imutabel: tidak ada peran yang boleh membuat/mengubah/menghapus/memulihkan. */
trait MemastikanPolicyImutabel
{
    private function assertPolicyImutabel(object $policy, Model $model): void
    {
        foreach (Role::cases() as $peran) {
            $user = User::factory()->role($peran)->make();

            $this->assertFalse($policy->create($user), "{$peran->value} tidak boleh create");
            $this->assertFalse($policy->update($user, $model), "{$peran->value} tidak boleh update");
            $this->assertFalse($policy->delete($user, $model), "{$peran->value} tidak boleh delete");
            $this->assertFalse($policy->restore($user, $model), "{$peran->value} tidak boleh restore");
        }
    }
}
