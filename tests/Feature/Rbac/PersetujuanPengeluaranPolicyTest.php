<?php

namespace Tests\Feature\Rbac;

use App\Models\PersetujuanPengeluaran;
use App\Policies\PersetujuanPengeluaranPolicy;
use Illuminate\Support\Facades\Gate;
use Tests\TestCase;

/**
 * Riwayat persetujuan pengeluaran bersifat imutabel: tidak ada peran yang boleh
 * membuat, mengubah, menghapus, atau memulihkannya lewat Policy.
 */
class PersetujuanPengeluaranPolicyTest extends TestCase
{
    use MemastikanPolicyImutabel;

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

        $this->assertPolicyImutabel($policy, $model);
    }
}
