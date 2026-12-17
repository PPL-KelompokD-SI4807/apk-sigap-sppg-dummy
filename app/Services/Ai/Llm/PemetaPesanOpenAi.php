<?php

namespace App\Services\Ai\Llm;

use stdClass;

/**
 * Pemetaan format ternormalisasi LlmClient ke Chat Completions kompatibel OpenAI:
 * system -> {role: system}; assistant {tool_calls} -> tool_calls function dengan arguments JSON string;
 * tool -> {role: tool} dengan galat ditandai DI DALAM konten bernonce (pembungkus tidak diubah);
 * peran lain selalu diperlakukan sebagai pengguna. Gambar tidak lewat chat() (model vision terpisah).
 */
final class PemetaPesanOpenAi
{
    /** Batas panjang argumen tool mentah dari penyedia (byte) sebelum di-decode. */
    private const MAX_RAW_ARGUMENTS = 65536;

    /**
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function pesan(array $messages, ?string $system = null): array
    {
        $out = [];

        if ($system !== null && $system !== '') {
            $out[] = ['role' => 'system', 'content' => $system];
        }

        foreach ($messages as $m) {
            $out[] = match ($m['role'] ?? 'user') {
                'tool' => self::pesanTool($m),
                'assistant' => self::pesanAsisten($m),
                default => self::pesanPengguna($m),
            };
        }

        return $out;
    }

    /** @param array<string, mixed> $m */
    private static function pesanTool(array $m): array
    {
        return [
            'role' => 'tool',
            'tool_call_id' => (string) ($m['tool_call_id'] ?? ''),
            'content' => self::tandaiGalat((string) ($m['content'] ?? ''), (bool) ($m['is_error'] ?? false)),
        ];
    }

    /** @param array<string, mixed> $m */
    private static function pesanAsisten(array $m): array
    {
        $content = is_string($m['content'] ?? null) && trim($m['content']) !== '' ? $m['content'] : null;
        $calls = array_values(array_map(fn (array $call) => self::panggilanAsisten($call), $m['tool_calls'] ?? []));
        $msg = ['role' => 'assistant', 'content' => $content ?? ($calls === [] ? '' : null)];

        if ($calls !== []) {
            $msg['tool_calls'] = $calls;
        }

        return $msg;
    }

    /** @param array<string, mixed> $call */
    private static function panggilanAsisten(array $call): array
    {
        $args = is_array($call['arguments'] ?? null) ? $call['arguments'] : [];

        return [
            'id' => (string) $call['id'],
            'type' => 'function',
            'function' => [
                'name' => (string) $call['name'],
                'arguments' => (string) json_encode($args === [] ? new stdClass : $args, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_PARTIAL_OUTPUT_ON_ERROR),
            ],
        ];
    }

    /** @param array<string, mixed> $m */
    private static function pesanPengguna(array $m): array
    {
        // Peran lain (termasuk 'system' palsu di riwayat) selalu diperlakukan sebagai pengguna.
        if (($m['images'] ?? []) !== []) {
            // Gambar wajib lewat readImages() (model vision terpisah, tanpa tool).
            throw new LlmException(new IntiGalatLlm('Gambar harus dibaca lewat model vision.', LlmException::GAMBAR_TIDAK_DIDUKUNG, null, 'gambar_di_chat'));
        }

        return ['role' => 'user', 'content' => (string) ($m['content'] ?? '')];
    }

    /**
     * @param  list<array{name: string, description: string, input_schema: array<string, mixed>}>  $tools
     * @return list<array<string, mixed>>
     */
    public static function tool(array $tools): array
    {
        return array_values(array_map(fn (array $t) => [
            'type' => 'function',
            'function' => [
                'name' => (string) $t['name'],
                'description' => (string) $t['description'],
                'parameters' => self::normalisasiSkema(is_array($t['input_schema'] ?? null) && $t['input_schema'] !== []
                    ? $t['input_schema']
                    : ['type' => 'object', 'properties' => []]),
            ],
        ], $tools));
    }

    /**
     * Argumen tool dari penyedia: string JSON (format OpenAI) atau array (sebagian penyedia).
     * Hanya objek JSON yang sah; selain itu valid=false dan tool tidak dijalankan.
     *
     * @return array{0: array<string, mixed>, 1: bool}
     */
    public static function argumen(mixed $raw): array
    {
        if (is_array($raw)) {
            return $raw === [] || ! array_is_list($raw) ? [$raw, true] : [[], false];
        }

        if (! is_string($raw) || strlen(trim($raw)) > self::MAX_RAW_ARGUMENTS) {
            return [[], false];
        }

        $raw = trim($raw);

        if ($raw === '') {
            return [[], true];
        }

        $object = json_decode($raw, false, 32);
        $array = $object instanceof stdClass ? json_decode($raw, true, 32) : null;

        return is_array($array) ? [$array, true] : [[], false];
    }

    /** Tandai hasil tool galat di DALAM blok bernonce (OpenAI tidak punya is_error). */
    private static function tandaiGalat(string $content, bool $isError): string
    {
        if (! $isError) {
            return $content;
        }

        if (preg_match('/^<hasil_tool_[0-9a-f]+>\n/', $content, $m) === 1) {
            return $m[0].'[galat_tool] '.substr($content, strlen($m[0]));
        }

        return '[galat_tool] '.$content;
    }

    /**
     * JSON Schema: 'properties' kosong harus objek ({}), bukan array ([]), agar diterima penyedia.
     *
     * @param  array<string, mixed>  $schema
     * @return array<string, mixed>
     */
    private static function normalisasiSkema(array $schema): array
    {
        foreach ($schema as $key => $value) {
            if ($key === 'properties' && $value === []) {
                $schema[$key] = new stdClass;
            } elseif (is_array($value)) {
                $schema[$key] = self::normalisasiSkema($value);
            }
        }

        return $schema;
    }
}
