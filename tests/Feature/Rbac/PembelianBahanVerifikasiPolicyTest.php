<?php

namespace Tests\Feature\Rbac;

use App\Enums\Role;
use App\Models\PembelianBahan;
use App\Policies\PembelianBahanPolicy;

/**
 * Verifikasi pembelian hanya oleh akuntan SPPG yang sama dan bukan pencatat pembelian (pemisahan tugas).
 */
class PembelianBahanVerifikasiPolicyTest extends SppgIsolationTestCase
{
    private function pembelian(int $sppgId, int $pencatatId): PembelianBahan
    {
        return (new PembelianBahan)->forceFill(['sppg_id' => $sppgId, 'dicatat_oleh' => $pencatatId]);
    }

    public function test_akuntan_sppg_sama_yang_bukan_pencatat_boleh_memverifikasi(): void
    {
        $pencatat = $this->makeUser(Role::StafGudang, $this->sppgA);
        $akuntan = $this->makeUser(Role::Akuntan, $this->sppgA);

        $this->assertTrue((new PembelianBahanPolicy)->verifikasi($akuntan, $this->pembelian($this->sppgA, $pencatat->id)));
    }

    public function test_pencatat_tidak_boleh_memverifikasi_pembeliannya_sendiri(): void
    {
        $akuntan = $this->makeUser(Role::Akuntan, $this->sppgA);

        $this->assertFalse((new PembelianBahanPolicy)->verifikasi($akuntan, $this->pembelian($this->sppgA, $akuntan->id)));
    }

    public function test_akuntan_sppg_lain_tidak_boleh_memverifikasi(): void
    {
        $pencatat = $this->makeUser(Role::StafGudang, $this->sppgA);
        $akuntanLain = $this->makeUser(Role::Akuntan, $this->sppgB);

        $this->assertFalse((new PembelianBahanPolicy)->verifikasi($akuntanLain, $this->pembelian($this->sppgA, $pencatat->id)));
    }

    public function test_peran_selain_akuntan_tidak_boleh_memverifikasi(): void
    {
        $pencatat = $this->makeUser(Role::StafGudang, $this->sppgA);
        $pembelian = $this->pembelian($this->sppgA, $pencatat->id);

        foreach ([Role::Admin, Role::KepalaSppg, Role::AhliGizi, Role::StafGudang, Role::Investor] as $peran) {
            $user = $this->makeUser($peran, $this->sppgA);

            $this->assertFalse((new PembelianBahanPolicy)->verifikasi($user, $pembelian), "{$peran->value} tidak boleh verifikasi");
        }
    }
}
