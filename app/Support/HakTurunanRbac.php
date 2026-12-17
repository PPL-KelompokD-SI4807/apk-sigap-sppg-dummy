<?php

namespace App\Support;

use App\Models\User;

/** Hak turunan RBAC: keputusan, aksi khusus, agregat, dan ability token. */
final class HakTurunanRbac
{
    /** True bila pengguna tidak punya hak C/U/D di modul mana pun (mis. investor, R-06a). */
    public static function readOnly(?User $user): bool
    {
        return preg_match('/[CUD]/', implode('', self::permissions($user))) !== 1;
    }

    /**
     * Hak memutuskan menurut konfigurasi keputusan RBAC, terpisah dari huruf C/U/D. Pengguna nonaktif/
     * terhapus tidak pernah boleh. Tidak memengaruhi readOnly().
     */
    public static function canDecide(?User $user, string $module): bool
    {
        MatriksRbac::assertModule($module);
        $role = MatriksRbac::peranAktif($user);

        return $role !== null && in_array($role->value, (array) config("rbac.keputusan.{$module}", []), true);
    }

    /**
     * Hak aksi khusus per peran menurut konfigurasi aksi RBAC. Pengguna nonaktif/terhapus tidak pernah boleh;
     * aksi yang tidak dikenal ditolak (fail closed).
     */
    public static function canAction(?User $user, string $aksi): bool
    {
        $role = MatriksRbac::peranAktif($user);

        return $role !== null && in_array($role->value, (array) config("rbac.aksi_peran.{$aksi}", []), true);
    }

    /**
     * Modul tempat pengguna berhak memutuskan, mis. investor -> ['persetujuan-menu'].
     *
     * @return list<string>
     */
    public static function decisionModules(?User $user): array
    {
        return array_values(array_filter(
            array_keys((array) config('rbac.keputusan', [])),
            fn (string $module) => MatriksRbac::hasModule($module) && self::canDecide($user, $module),
        ));
    }

    /**
     * True bila pengguna boleh membaca AGREGAT modul (hitungan per kategori tanpa data pribadi):
     * punya hak R penuh (bukan R*) atau perannya tercantum di konfigurasi agregat modul.
     */
    public static function canAggregate(?User $user, string $module): bool
    {
        MatriksRbac::assertModule($module);

        if (MatriksRbac::can($user, $module, 'R') && ! MatriksRbac::isSelfOnly($user, $module, 'R')) {
            return true;
        }

        $role = MatriksRbac::peranAktif($user);

        return $role !== null && in_array($role->value, (array) config("rbac.agregat.{$module}", []), true);
    }

    /**
     * Modul yang hanya boleh dibaca agregatnya oleh pengguna (tanpa hak R), mis. investor ->
     * ['penerima-manfaat']. Dipakai Mini App untuk menu agregat.
     *
     * @return list<string>
     */
    public static function aggregateOnlyModules(?User $user): array
    {
        return array_values(array_filter(
            array_keys((array) config('rbac.agregat', [])),
            fn (string $module) => MatriksRbac::hasModule($module) && MatriksRbac::letters($user, $module) === '' && self::canAggregate($user, $module),
        ));
    }

    /**
     * Slug modul yang punya minimal satu hak untuk pengguna.
     *
     * @return list<string>
     */
    public static function allowedModules(?User $user): array
    {
        return array_keys(self::permissions($user));
    }

    /**
     * Peta modul -> huruf efektif (tanpa modul yang kosong), mis. ['sppg' => 'RU'].
     *
     * @return array<string, string>
     */
    public static function permissions(?User $user): array
    {
        $result = [];

        foreach (MatriksRbac::modules() as $module) {
            $letters = MatriksRbac::letters($user, $module);

            if ($letters !== '') {
                $result[$module] = $letters;
            }
        }

        return $result;
    }

    /**
     * Ability token Sanctum: "role:<role>" + "<modul>:<huruf>" (informatif; otorisasi
     * tetap dihitung ulang dari peran terkini di basis data).
     *
     * @return list<string>
     */
    public static function abilities(User $user): array
    {
        $abilities = ['role:'.$user->role->value];

        foreach (self::permissions($user) as $module => $letters) {
            foreach (str_split(str_replace('*', '', $letters)) as $letter) {
                $abilities[] = "{$module}:{$letter}";
            }
        }

        foreach (self::decisionModules($user) as $module) {
            $abilities[] = "{$module}:putuskan";
        }

        return $abilities;
    }
}
