<?php

namespace App\Services\Ai\Llm;

/** Batas keluaran dan ukuran gambar untuk penyedia kompatibel OpenAI. */
final class BatasTokenOpenAi
{
    public function __construct(
        public readonly int $maxTokens = 1024,
        public readonly int $visionMaxTokens = 800,
        public readonly int $visionMaxBase64Bytes = 4 * 1024 * 1024,
    ) {}

    /** @param array<string, mixed> $c config('ai.openai_compat') */
    public static function dariConfig(array $c): self
    {
        return new self(
            maxTokens: max(1, (int) ($c['max_tokens'] ?? 1024)),
            visionMaxTokens: max(1, (int) ($c['vision_max_tokens'] ?? 800)),
            visionMaxBase64Bytes: max(1, (int) ($c['vision_max_base64_bytes'] ?? 4 * 1024 * 1024)),
        );
    }
}
