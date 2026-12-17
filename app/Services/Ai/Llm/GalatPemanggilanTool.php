<?php

namespace App\Services\Ai\Llm;

/** Ambil hanya diagnostik terstruktur untuk tool yang ditawarkan, tanpa meneruskan pesan mentah. */
final class GalatPemanggilanTool
{
    /**
     * @param  array<string, mixed>  $error
     * @param  array<int, mixed>  $tools
     * @return array<string, mixed>
     */
    public static function ringkas(array $error, array $tools): array
    {
        $pesan = substr($error['message'], 0, 4000);
        $skema = self::skemaDitawarkan($tools);
        $tool = preg_match('/\bfor tool [`\'"]?([A-Za-z0-9_.-]{1,64})/', $pesan, $cocok) === 1 && isset($skema[$cocok[1]]) ? $cocok[1] : null;

        $info = ['masalah' => self::masalah($pesan)];

        if ($tool !== null) {
            $info['tool'] = $tool;
            preg_match_all('#(?<![A-Za-z0-9_])(/[A-Za-z0-9_]{1,64}(?:/[A-Za-z0-9_]{1,64}){0,5})#', $pesan, $semua);
            $jalur = $semua[1];

            // "missing properties: 'a', 'b'" -> /a, /b.
            if (preg_match('/missing propert[a-z]*:?\s*((?:[`\'"][A-Za-z0-9_]{1,64}[`\'"][,\s]*){1,10})/i', $pesan, $propertiWajib) === 1) {
                preg_match_all('/[A-Za-z0-9_]{1,64}/', $propertiWajib[1], $wajib);

                foreach ($wajib[0] as $properti) {
                    $jalur[] = '/'.$properti;
                }
            }

            // Segmen pertama = nama properti skema tool; indeks hanya \d{1,2} (deret angka panjang/NIK dibuang).
            $jalur = JalurSkema::saring($jalur, JalurSkema::namaProperti($skema[$tool]));

            if ($jalur !== []) {
                $info['jalur'] = $jalur;
            }

            $argumen = self::argumenGagal($error['failed_generation'] ?? null, $tool);

            if ($argumen !== null) {
                $info['argumen'] = $argumen;
            }
        }

        return $info;
    }

    /**
     * Objek argumen dari failed_generation (`{"name": ..., "arguments": {...}|"<json>"}`, boleh dibungkus larik/`tool_calls`)
     * HANYA untuk tool $tool. Bentuk lain / nama lain = null.
     *
     * @return array<string, mixed>|null
     */
    private static function argumenGagal(mixed $mentah, string $tool): ?array
    {
        if (! is_string($mentah) || $mentah === '' || strlen($mentah) > 16000) {
            return null;
        }

        $json = json_decode($mentah, true, 8);
        $calon = is_array($json) && array_is_list($json) ? ($json[0] ?? null) : $json;
        $calon = is_array($calon['tool_calls'][0] ?? null) ? $calon['tool_calls'][0] : $calon;
        $calon = is_array($calon['function'] ?? null) ? $calon['function'] : $calon;

        if (! is_array($calon) || ($calon['name'] ?? null) !== $tool) {
            return null;
        }

        $argumen = $calon['arguments'] ?? $calon['parameters'] ?? null;
        $argumen = is_string($argumen) ? json_decode($argumen, true, 8) : $argumen;

        return is_array($argumen) && ($argumen === [] || ! array_is_list($argumen)) ? $argumen : null;
    }

    /** @return array<string, array> */
    private static function skemaDitawarkan(array $tools): array
    {
        $skema = [];

        foreach ($tools as $tool) {
            $fungsi = is_array($tool['function'] ?? null) ? $tool['function'] : [];

            if (is_string($fungsi['name'] ?? null)) {
                $skema[$fungsi['name']] = is_array($fungsi['parameters'] ?? null) ? $fungsi['parameters'] : [];
            }
        }

        return $skema;
    }

    /** @return list<string> */
    private static function masalah(string $pesan): array
    {
        $masalah = [];

        foreach ([
            'tool_tak_ditawarkan' => '/not in request\.tools|unknown tool|tool .* does not exist/i',
            'tipe' => '/expected [a-z]+.{0,20}but got|invalid type/i',
            'wajib' => '/missing propert|is required/i',
            'tak_dikenal' => '/additional ?propert|not allowed/i',
            'enum' => '/must be one of|\benum\b/i',
            'batas' => '/minimum|maximum|min(?:Length|Items)|max(?:Length|Items)|less than|greater than|too (?:long|short|many|few)/i',
            'format' => '/failed to (?:call|parse)|invalid json|malformed/i',
        ] as $kode => $pola) {
            if (preg_match($pola, $pesan) === 1) {
                $masalah[] = $kode;
            }
        }

        return $masalah === [] ? ['lain'] : $masalah;
    }
}
