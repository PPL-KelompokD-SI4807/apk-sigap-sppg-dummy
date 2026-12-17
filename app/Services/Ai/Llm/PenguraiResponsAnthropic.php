<?php

namespace App\Services\Ai\Llm;

use Illuminate\Http\Client\Response;

/** Penguraian respons Anthropic Messages menjadi LlmResponse; body galat penyedia tidak diteruskan. */
final class PenguraiResponsAnthropic
{
    public static function urai(Response $response, string $modelCadangan): LlmResponse
    {
        if (! $response->successful()) {
            // Body galat penyedia tidak diteruskan (bisa memuat potongan prompt).
            throw LlmException::fromStatus($response->status());
        }

        $json = $response->json();

        if (! is_array($json) || ! is_array($json['content'] ?? null)) {
            throw LlmException::invalidResponse();
        }

        [$text, $calls] = self::blok($json['content']);

        return new LlmResponse([
            'text' => implode("\n", $text),
            'toolCalls' => $calls,
            'stopReason' => is_string($json['stop_reason'] ?? null) ? $json['stop_reason'] : null,
            'model' => is_string($json['model'] ?? null) ? $json['model'] : $modelCadangan,
            'inputTokens' => (int) ($json['usage']['input_tokens'] ?? 0),
            'outputTokens' => (int) ($json['usage']['output_tokens'] ?? 0),
        ]);
    }

    /**
     * @param  list<mixed>  $content
     * @return array{0: list<string>, 1: list<ToolCall>}
     */
    private static function blok(array $content): array
    {
        $text = [];
        $calls = [];

        foreach ($content as $block) {
            $type = $block['type'] ?? null;

            if ($type === 'text' && is_string($block['text'] ?? null)) {
                $text[] = $block['text'];
            } elseif ($type === 'tool_use' && is_string($block['name'] ?? null) && is_string($block['id'] ?? null)) {
                $input = $block['input'] ?? null;
                $calls[] = new ToolCall($block['id'], $block['name'], is_array($input) ? $input : [], is_array($input));
            }
        }

        return [$text, $calls];
    }
}
