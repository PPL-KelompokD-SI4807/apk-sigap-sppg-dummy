<?php

namespace Tests\Feature\Rbac;

use App\Models\PengajuanMenu;
use App\Policies\PengajuanMenuPolicy;
use Tests\TestCase;

/**
 * Pengajuan menu imutabel: tidak ada peran yang boleh membuat, mengubah, menghapus,
 * atau memulihkannya lewat Policy.
 */
class PengajuanMenuPolicyTest extends TestCase
{
    use MemastikanPolicyImutabel;

    public function test_tidak_ada_peran_yang_boleh_mengubah_pengajuan_menu(): void
    {
        $policy = new PengajuanMenuPolicy;
        $model = new PengajuanMenu;

        $this->assertPolicyImutabel($policy, $model);
    }
}
