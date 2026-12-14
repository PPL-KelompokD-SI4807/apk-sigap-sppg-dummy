<?php

namespace Tests\Feature\Rbac;

use App\Enums\Role;
use App\Models\PembelianBahan;
use App\Models\User;
use App\Policies\PembelianBahanPolicy;
use Tests\TestCase;

/**
 * Pembelian bahan tidak pernah dihapus: delete dan restore ditolak untuk semua peran, termasuk admin.
 */
class PembelianBahanHapusPolicyTest extends TestCase
{
    public function test_tidak_ada_peran_yang_boleh_menghapus_atau_memulihkan_pembelian(): void
    {
        $policy = new PembelianBahanPolicy;
        $model = new PembelianBahan;

        foreach (Role::cases() as $peran) {
            $user = User::factory()->role($peran)->make();

            $this->assertFalse($policy->delete($user, $model), "{$peran->value} tidak boleh delete");
            $this->assertFalse($policy->restore($user, $model), "{$peran->value} tidak boleh restore");
        }
    }
}
