<?php

namespace App\Services\Ai\Llm;

/** Kebijakan percobaan ulang permintaan LLM: jumlah ulang, jeda dasar, dan batas Retry-After yang dihormati. */
final class KebijakanUlangLlm
{
    public function __construct(
        public readonly int $retries = 1,
        public readonly int $retrySleepMs = 500,
        public readonly int $retryAfterMaxSeconds = 3,
    ) {}

    /** @param array<string, mixed> $c bagian config penyedia (ai.openai_compat) */
    public static function dariConfig(array $c): self
    {
        return new self(
            retries: (int) ($c['retries'] ?? 1),
            retrySleepMs: max(0, (int) ($c['retry_sleep_ms'] ?? 500)),
            retryAfterMaxSeconds: max(0, (int) ($c['retry_after_max_seconds'] ?? 3)),
        );
    }
}
