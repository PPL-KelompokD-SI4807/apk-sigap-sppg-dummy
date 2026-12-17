<?php

namespace App\Services\Ai\Llm;

/** Respons LLM ternormalisasi: teks dan/atau daftar tool call. */
final class LlmResponse
{
    public readonly string $text;

    /** @var list<ToolCall> */
    public readonly array $toolCalls;

    public readonly ?string $stopReason;

    public readonly ?string $model;

    public readonly int $inputTokens;

    public readonly int $outputTokens;

    /**
     * @param  array{text?: string, toolCalls?: list<ToolCall>, stopReason?: ?string, model?: ?string,
     *               inputTokens?: int, outputTokens?: int}  $data
     */
    public function __construct(array $data = [])
    {
        $this->text = $data['text'] ?? '';
        $this->toolCalls = $data['toolCalls'] ?? [];
        $this->stopReason = $data['stopReason'] ?? null;
        $this->model = $data['model'] ?? null;
        $this->inputTokens = $data['inputTokens'] ?? 0;
        $this->outputTokens = $data['outputTokens'] ?? 0;
    }

    public static function text(string $text): self
    {
        return new self(['text' => $text, 'stopReason' => 'end_turn']);
    }

    /**
     * Satu atau beberapa tool call (untuk FakeLlmClient/tes).
     *
     * @param  array<string, mixed>  $arguments
     */
    public static function toolCall(string $name, array $arguments = [], ?string $id = null, string $text = ''): self
    {
        return new self(['text' => $text, 'toolCalls' => [new ToolCall($id ?? 'call_'.bin2hex(random_bytes(4)), $name, $arguments)], 'stopReason' => 'tool_use']);
    }

    /** @param list<ToolCall> $calls */
    public static function toolCalls(array $calls, string $text = ''): self
    {
        return new self(['text' => $text, 'toolCalls' => $calls, 'stopReason' => 'tool_use']);
    }

    public function hasToolCalls(): bool
    {
        return $this->toolCalls !== [];
    }
}
