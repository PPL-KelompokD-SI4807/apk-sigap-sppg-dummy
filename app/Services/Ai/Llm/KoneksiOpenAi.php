<?php

namespace App\Services\Ai\Llm;

/** Koneksi penyedia kompatibel OpenAI: alamat, kunci, model chat, dan model vision terpisah. */
final class KoneksiOpenAi
{
    public function __construct(
        public readonly ?string $baseUrl,
        public readonly ?string $apiKey,
        public readonly ?string $model,
        public readonly ?string $visionModel = null,
    ) {}

    /** @param array<string, mixed> $c config('ai.openai_compat') */
    public static function dariConfig(array $c): self
    {
        $str = fn (mixed $v): ?string => is_string($v) && trim($v) !== '' ? trim($v) : null;

        return new self(
            baseUrl: $str($c['base_url'] ?? null),
            apiKey: $str($c['api_key'] ?? null),
            model: $str($c['model'] ?? null),
            visionModel: $str($c['vision_model'] ?? null),
        );
    }
}
