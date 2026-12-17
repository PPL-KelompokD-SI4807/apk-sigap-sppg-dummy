<?php

namespace App\Support;

use App\Enums\Role;
use App\Models\User;

/**
 * Penerapan matriks CRUD Tabel 5 (config/rbac.php). Fasad delegasi ke MatriksRbac
 * (huruf efektif) dan HakTurunanRbac (keputusan/aksi/agregat/ability).
 *
 * Huruf: C (create), R (read), U (update), D (delete lunak). Pengguna nonaktif/terhapus
 * tidak memiliki hak apa pun. Modul/huruf tak dikenal melempar exception (cegah salah ketik
 * yang diam-diam memberi/menolak akses).
 */
final class Rbac
{
    public const LETTERS = MatriksRbac::LETTERS;

    /** @return list<string> */
    public static function modules(): array
    {
        return MatriksRbac::modules();
    }

    public static function hasModule(string $module): bool
    {
        return MatriksRbac::hasModule($module);
    }

    /** Sel mentah matriks untuk peran (mis. "CRU", "R*", ""). */
    public static function cell(Role|string $role, string $module): string
    {
        return MatriksRbac::cell($role, $module);
    }

    /** Huruf efektif pengguna untuk modul setelah aturan unit relawan diterapkan. */
    public static function letters(?User $user, string $module): string
    {
        return MatriksRbac::letters($user, $module);
    }

    public static function can(?User $user, string $module, string $letter): bool
    {
        return MatriksRbac::can($user, $module, $letter);
    }

    /** True bila hak $letter hanya untuk record milik sendiri (sel bertanda "*"). */
    public static function isSelfOnly(?User $user, string $module, string $letter): bool
    {
        return MatriksRbac::isSelfOnly($user, $module, $letter);
    }

    /** True bila pengguna tidak punya hak C/U/D di modul mana pun (mis. investor, R-06a). */
    public static function readOnly(?User $user): bool
    {
        return HakTurunanRbac::readOnly($user);
    }

    /** Hak memutuskan (config('rbac.keputusan')), terpisah dari huruf C/U/D. */
    public static function canDecide(?User $user, string $module): bool
    {
        return HakTurunanRbac::canDecide($user, $module);
    }

    /** Hak aksi khusus per peran; aksi tidak dikenal ditolak (fail closed). */
    public static function canAction(?User $user, string $aksi): bool
    {
        return HakTurunanRbac::canAction($user, $aksi);
    }

    /** @return list<string> Modul tempat pengguna berhak memutuskan. */
    public static function decisionModules(?User $user): array
    {
        return HakTurunanRbac::decisionModules($user);
    }

    /** True bila pengguna boleh membaca AGREGAT modul tanpa data pribadi. */
    public static function canAggregate(?User $user, string $module): bool
    {
        return HakTurunanRbac::canAggregate($user, $module);
    }

    /** @return list<string> Modul yang hanya boleh dibaca agregatnya oleh pengguna. */
    public static function aggregateOnlyModules(?User $user): array
    {
        return HakTurunanRbac::aggregateOnlyModules($user);
    }

    /** Sub-jenis data yang boleh dikelola pengguna; null = tidak dibatasi. */
    public static function unitScope(?User $user, string $module): ?string
    {
        return MatriksRbac::unitScope($user, $module);
    }

    /** True bila pengguna boleh $letter pada sub-jenis $jenis modul. */
    public static function canForJenis(?User $user, string $module, string $letter, string $jenis): bool
    {
        return MatriksRbac::canForJenis($user, $module, new JenisHak($letter, $jenis));
    }

    /** Aturan kepemilikan untuk huruf, atau null. */
    public static function ownerRule(?User $user, string $letter): ?string
    {
        return MatriksRbac::ownerRule($user, $letter);
    }

    /** @return list<string> Slug modul yang punya minimal satu hak untuk pengguna. */
    public static function allowedModules(?User $user): array
    {
        return HakTurunanRbac::allowedModules($user);
    }

    /** @return array<string, string> Peta modul -> huruf efektif (tanpa modul kosong). */
    public static function permissions(?User $user): array
    {
        return HakTurunanRbac::permissions($user);
    }

    /** @return list<string> Ability token Sanctum (informatif; otorisasi dihitung ulang). */
    public static function abilities(User $user): array
    {
        return HakTurunanRbac::abilities($user);
    }
}
