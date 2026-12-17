<?php

namespace App\Services\Ai\Llm;

use stdClass;

/** Pemetaan format ternormalisasi LlmClient ke blok Anthropic Messages (tool_use/tool_result/image). */
final class PemetaPesanAnthropic
{
    /**
     * @param  list<array<string, mixed>>  $messages
     * @return list<array<string, mixed>>
     */
    public static function pesan(array $messages): array
    {
        $out = [];
        $pendingResults = [];

        foreach ($messages as $m) {
            if (($m['role'] ?? 'user') === 'tool') {
                $pendingResults[] = self::hasilTool($m);

                continue;
            }

            if ($pendingResults !== []) {
                $out[] = ['role' => 'user', 'content' => $pendingResults];
                $pendingResults = [];
            }

            $out[] = ($m['role'] ?? 'user') === 'assistant' ? self::pesanAsisten($m) : self::pesanPengguna($m);
        }

        if ($pendingResults !== []) {
            $out[] = ['role' => 'user', 'content' => $pendingResults];
        }

        return $out;
    }

    /** @param array<string, mixed> $m */
    private static function hasilTool(array $m): array
    {
        return [
            'type' => 'tool_result',
            'tool_use_id' => (string) ($m['tool_call_id'] ?? ''),
            'content' => (string) ($m['content'] ?? ''),
            'is_error' => (bool) ($m['is_error'] ?? false),
        ];
    }

    /** @param array<string, mixed> $m */
    private static function pesanAsisten(array $m): array
    {
        $blocks = [];

        if (is_string($m['content'] ?? null) && trim($m['content']) !== '') {
            $blocks[] = ['type' => 'text', 'text' => $m['content']];
        }

        foreach ($m['tool_calls'] ?? [] as $call) {
            $args = $call['arguments'] ?? [];
            $blocks[] = [
                'type' => 'tool_use',
                'id' => (string) $call['id'],
                'name' => (string) $call['name'],
                'input' => $args === [] ? new stdClass : $args,
            ];
        }

        return ['role' => 'assistant', 'content' => $blocks === [] ? [['type' => 'text', 'text' => '.']] : $blocks];
    }

    /** @param array<string, mixed> $m */
    private static function pesanPengguna(array $m): array
    {
        $blocks = [];

        foreach ($m['images'] ?? [] as $image) {
            $blocks[] = [
                'type' => 'image',
                'source' => ['type' => 'base64', 'media_type' => (string) $image['media_type'], 'data' => (string) $image['data']],
            ];
        }

        $blocks[] = ['type' => 'text', 'text' => (string) ($m['content'] ?? '')];

        return ['role' => 'user', 'content' => $blocks];
    }
}
