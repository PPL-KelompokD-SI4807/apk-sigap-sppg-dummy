<?php

namespace App\Services\Ai\Llm;

use Illuminate\Http\Client\Response;

/**
 * Penguraian respons Chat Completions menjadi LlmResponse. Field reasoning / reasoning_content
 * (gpt-oss, DeepSeek) dan blok <think> dibuang: tidak diteruskan, tidak di-log.
 */
final class PenguraiResponsOpenAi
{
    /** Batas jumlah tool call yang diterima dari satu respons (sisanya dibuang). */
    private const MAX_TOOL_CALLS = 20;

    public static function urai(Response $response, string $model): LlmResponse
    {
        $json = $response->json();
        $message = is_array($json) ? ($json['choices'][0]['message'] ?? null) : null;

        if (! is_array($message)) {
            throw LlmException::invalidResponse();
        }

        $usage = is_array($json['usage'] ?? null) ? $json['usage'] : [];
        $finish = $json['choices'][0]['finish_reason'] ?? null;

        return new LlmResponse([
            'text' => self::teksKonten($message['content'] ?? null),
            'toolCalls' => self::panggilanTool($message),
            'stopReason' => is_string($finish) ? mb_substr($finish, 0, 32) : null,
            'model' => is_string($json['model'] ?? null) ? mb_substr($json['model'], 0, 100) : $model,
            'inputTokens' => max(0, (int) ($usage['prompt_tokens'] ?? 0)),
            'outputTokens' => max(0, (int) ($usage['completion_tokens'] ?? 0)),
        ]);
    }

    /**
     * @param  array<string, mixed>  $message
     * @return list<ToolCall>
     */
    private static function panggilanTool(array $message): array
    {
        $calls = [];
        $seen = [];

        foreach (is_array($message['tool_calls'] ?? null) ? $message['tool_calls'] : [] as $call) {
            if (count($calls) >= self::MAX_TOOL_CALLS) {
                break;
            }

            $parsed = self::satuPanggilan($call, $seen);

            if ($parsed !== null) {
                $seen[$parsed->id] = true;
                $calls[] = $parsed;
            }
        }

        return $calls;
    }

    /** @param array<string, bool> $seen id yang sudah dipakai pada respons ini */
    private static function satuPanggilan(mixed $call, array $seen): ?ToolCall
    {
        $function = is_array($call) ? ($call['function'] ?? null) : null;

        if (! is_array($function) || ! is_string($function['name'] ?? null) || $function['name'] === ''
            || (isset($call['type']) && $call['type'] !== 'function')) {
            return null;
        }

        $id = is_string($call['id'] ?? null) && preg_match('/^[A-Za-z0-9_.:-]{1,128}$/', $call['id']) === 1 && ! isset($seen[$call['id']])
            ? $call['id']
            : 'call_'.bin2hex(random_bytes(6));

        [$arguments, $valid] = PemetaPesanOpenAi::argumen($function['arguments'] ?? null);

        return new ToolCall($id, mb_substr($function['name'], 0, 64), $arguments, $valid);
    }

    /** Teks jawaban tanpa penalaran model (<think>...</think>); field reasoning tidak pernah dibaca. */
    private static function teksKonten(mixed $content): string
    {
        if (is_array($content)) {
            $content = implode("\n", array_map(
                fn ($part) => is_array($part) && ($part['type'] ?? null) === 'text' && is_string($part['text'] ?? null) ? $part['text'] : '',
                $content,
            ));
        }

        if (! is_string($content)) {
            return '';
        }

        $content = (string) preg_replace('#<think>.*?</think>#is', '', $content);
        $open = stripos($content, '<think>');

        if ($open !== false) {
            $content = substr($content, 0, $open);
        }

        return trim($content);
    }
}
