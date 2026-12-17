<?php

namespace App\Services\Ai\Tools;

/**
 * Pembuang argumen terlindungi (sppg_id, user_id, role, created_by, dan sejenisnya) dari argumen
 * tool buatan model: nilai itu hanya boleh berasal dari server, tidak pernah dari LLM.
 */
final class PenyaringArgumenTerlindungi
{
    /**
     * Buang argumen terlindungi untuk tool tertentu. Tool biasa: sama dengan stripProtected().
     * Tool yang secara eksplisit menerima sebagian argumen terlindungi (mis. tool undangan/peran
     * pengguna menerima role, unit, sppg_id sebagai isian sah yang divalidasi enum + Form
     * Request) hanya mempertahankan kunci itu di tingkat atas dan hanya bila termasuk
     * ArgumentValidator::DAPAT_DIIZINKAN; di level bersarang dan untuk tool lain kunci tetap dibuang.
     *
     * @param  array<string, mixed>  $arguments
     * @return array{0: array<string, mixed>, 1: list<string>}
     */
    public static function stripProtectedFor(AiTool $tool, array $arguments): array
    {
        $protected = array_map('strtolower', (array) config('ai.protected_arguments', []));
        $izin = $tool instanceof MenerimaArgumenTerlindungi
            ? array_values(array_intersect(array_map('strtolower', $tool->argumenTerlindungiSah()), ArgumentValidator::DAPAT_DIIZINKAN))
            : [];

        $dipertahankan = [];

        foreach ($izin as $kunci) {
            if (array_key_exists($kunci, $arguments)) {
                $dipertahankan[$kunci] = $arguments[$kunci];
                unset($arguments[$kunci]);
            }
        }

        [$bersih, $dibuang] = self::stripProtected($arguments, $protected);

        return [$bersih + $dipertahankan, $dibuang];
    }

    /**
     * Buang argumen terlindungi di semua level.
     *
     * @param  array<string, mixed>  $arguments
     * @param  list<string>  $protected
     * @param  array{prefix: string, depth: int}  $konteks  jalur dan kedalaman rekursi saat ini
     * @return array{0: array<string, mixed>, 1: list<string>} argumen bersih dan path yang dibuang
     */
    public static function stripProtected(array $arguments, array $protected, array $konteks = ['prefix' => '', 'depth' => 0]): array
    {
        $removed = [];
        $prefix = $konteks['prefix'];
        $depth = $konteks['depth'];

        if ($depth > ArgumentValidator::MAX_DEPTH) {
            return [$arguments, $removed];
        }

        foreach ($arguments as $key => $value) {
            $path = $prefix === '' ? (string) $key : $prefix.'.'.$key;

            if (is_string($key) && in_array(strtolower($key), $protected, true)) {
                unset($arguments[$key]);
                $removed[] = $path;

                continue;
            }

            if (is_array($value)) {
                [$arguments[$key], $nested] = self::stripProtected($value, $protected, ['prefix' => $path, 'depth' => $depth + 1]);
                $removed = array_merge($removed, $nested);
            }
        }

        return [$arguments, $removed];
    }
}
