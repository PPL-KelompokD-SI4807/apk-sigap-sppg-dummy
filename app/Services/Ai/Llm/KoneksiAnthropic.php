<?php

namespace App\Services\Ai\Llm;

/** Koneksi Anthropic Messages API: kunci, model, alamat, dan versi API. */
final class KoneksiAnthropic
{
    public function __construct(
        public readonly ?string $apiKey,
        public readonly string $model,
        public readonly string $baseUrl = 'https://api.anthropic.com',
        public readonly string $version = '2023-06-01',
    ) {}

    /** @param array<string, mixed> $c config('ai.anthropic') */
    public static function dariConfig(array $c): self
    {
        return new self(
            apiKey: is_string($c['api_key'] ?? null) ? $c['api_key'] : null,
            model: (string) ($c['model'] ?? 'claude-sonnet-4-5'),
            baseUrl: (string) ($c['base_url'] ?? 'https://api.anthropic.com'),
            version: (string) ($c['version'] ?? '2023-06-01'),
        );
    }
}
