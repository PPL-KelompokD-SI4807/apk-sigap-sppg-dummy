<?php

namespace Tests\Support;

use App\Enums\Role;
use App\Models\User;

/**
 * Pembuatan pengguna skenario login web: berkredensial, belum aktivasi,
 * tanpa Telegram, dan Admin. Dipakai basis tes login web dan browser
 * tepercaya agar rantai factory yang sama tidak disalin di kelas turunan.
 */
trait BantuanPenggunaWeb
{
    /**
     * Pengguna berkredensial untuk skenario login web.
     *
     * @param  array<string, mixed>  $atribut
     * @param  array{sandi?: string, role?: Role}  $opsi
     */
    protected function buatPenggunaKredensial(string $username, array $atribut = [], array $opsi = []): User
    {
        ['sandi' => $sandi, 'role' => $role] = $opsi + ['sandi' => self::SANDI, 'role' => Role::AhliGizi];

        $pabrik = User::factory()->role($role)->denganKredensial($username, $sandi);

        return $pabrik->create($atribut);
    }

    /**
     * Pengguna tanpa kredensial (belum aktivasi) untuk skenario login web.
     *
     * @param  array<string, mixed>  $atribut
     */
    protected function buatPenggunaTanpaKredensial(array $atribut = [], Role $role = Role::AhliGizi): User
    {
        return User::factory()->role($role)->create($atribut);
    }

    /**
     * Admin berkredensial untuk skenario login web.
     *
     * @param  array<string, mixed>  $atribut
     */
    protected function buatAdminKredensial(string $username, array $atribut = []): User
    {
        $pabrik = User::factory()->admin()->denganKredensial($username, self::SANDI);

        return $pabrik->create($atribut);
    }

    /**
     * Pengguna berkredensial tanpa Telegram terhubung.
     *
     * @param  array<string, mixed>  $atribut
     */
    protected function buatPenggunaTanpaTelegram(string $username, array $atribut = []): User
    {
        $pabrik = User::factory()->role(Role::AhliGizi)->denganKredensial($username, self::SANDI);

        return $pabrik->withoutTelegram()->create($atribut);
    }
}
