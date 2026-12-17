<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;
use InvalidArgumentException;

/**
 * Matriks CRUD Tabel 5 (config/rbac.php) dan huruf efektif pengguna.
 *
 * Huruf: C (create), R (read), U (update), D (delete lunak). Pengguna nonaktif/terhapus
 * tidak memiliki hak apa pun. Modul/huruf tak dikenal melempar exception (cegah salah ketik
 * yang diam-diam memberi/menolak akses).
 */
final class MatriksRbac
{
    public const LETTERS = ['C', 'R', 'U', 'D'];

    /** @return list<string> */
    public static function modules(): array
    {
        return array_keys(config('rbac.modules', []));
    }

    public static function hasModule(string $module): bool
    {
        return array_key_exists($module, config('rbac.modules', []));
    }

    /** Peran pengguna yang boleh diautentikasi, atau null bila tidak punya hak apa pun. */
    public static function peranAktif(?User $user): ?Role
    {
        return $user !== null && $user->canAuthenticate() && $user->role instanceof Role ? $user->role : null;
    }

    /**
     * Sel mentah matriks untuk peran (mis. "CRU", "R*", "").
     */
    public static function cell(Role|string $role, string $module): string
    {
        self::assertModule($module);
        $role = $role instanceof Role ? $role->value : $role;

        return (string) (config("rbac.modules.{$module}.{$role}") ?? '');
    }

    /**
     * Huruf efektif pengguna untuk modul setelah aturan unit relawan diterapkan.
     * Contoh: "CRU", "R", "". Tanda "*" dipertahankan (lihat isSelfOnly()).
     */
    public static function letters(?User $user, string $module): string
    {
        self::assertModule($module);
        $role = self::peranAktif($user);

        if ($role === null) {
            return '';
        }

        return self::unitDiizinkan($user, $role, $module) ? self::cellEfektif($role, $module) : '';
    }

    public static function can(?User $user, string $module, string $letter): bool
    {
        self::assertLetter($letter);

        return str_contains(self::letters($user, $module), $letter);
    }

    /**
     * True bila hak $letter hanya untuk record milik sendiri (sel bertanda "*", mis. "R*").
     */
    public static function isSelfOnly(?User $user, string $module, string $letter): bool
    {
        self::assertLetter($letter);
        $letters = self::letters($user, $module);
        $pos = strpos($letters, $letter);

        return $pos !== false && ($letters[$pos + 1] ?? '') === '*';
    }

    /**
     * Sub-jenis data yang boleh dikelola pengguna untuk modul (mis. jadwal relawan dapur ->
     * 'produksi', relawan distribusi -> 'distribusi'). Null = tidak dibatasi sub-jenis.
     */
    public static function unitScope(?User $user, string $module): ?string
    {
        self::assertModule($module);

        if ($user === null || ! $user->role instanceof Role) {
            return null;
        }

        $map = config("rbac.unit_rules.{$user->role->value}.{$module}.jenis");

        if (! is_array($map)) {
            return null;
        }

        // Relawan tanpa unit tidak boleh mengelola sub-jenis apa pun.
        return $map[$user->unit?->value ?? ''] ?? '__none__';
    }

    /**
     * True bila pengguna boleh huruf pada sub-jenis modul (mis. jadwal 'distribusi').
     */
    public static function canForJenis(?User $user, string $module, JenisHak $hak): bool
    {
        if (! self::can($user, $module, $hak->letter)) {
            return false;
        }

        $scope = self::unitScope($user, $module);

        return $scope === null || $scope === $hak->jenis;
    }

    /**
     * Aturan kepemilikan untuk huruf (mis. relawan U -> 'own_same_day'), atau null.
     */
    public static function ownerRule(?User $user, string $letter): ?string
    {
        if ($user === null || ! $user->role instanceof Role) {
            return null;
        }

        return config("rbac.owner_rules.{$user->role->value}.{$letter}");
    }

    public static function assertModule(string $module): void
    {
        if (! self::hasModule($module)) {
            throw new InvalidArgumentException("Modul RBAC tidak dikenal: {$module}");
        }
    }

    public static function assertLetter(string $letter): void
    {
        if (! in_array($letter, self::LETTERS, true)) {
            throw new InvalidArgumentException("Huruf RBAC tidak dikenal: {$letter}");
        }
    }

    /** Sel matriks setelah aturan investor baca saja (R-06a). */
    private static function cellEfektif(Role $role, string $module): string
    {
        $cell = self::cell($role, $module);

        // Investor baca saja (R-06a): huruf tulis dibuang walau matriks salah isi.
        return $role === Role::Investor ? (string) preg_replace('/[CUD]/', '', $cell) : $cell;
    }

    /** Aturan unit relawan: tanpa aturan selalu diizinkan; dengan aturan unit harus tercantum. */
    private static function unitDiizinkan(User $user, Role $role, string $module): bool
    {
        $rule = config("rbac.unit_rules.{$role->value}.{$module}");

        if (! is_array($rule)) {
            return true;
        }

        $unit = $user->unit?->value;

        return $unit !== null && in_array($unit, $rule['units'] ?? [], true);
    }
}
