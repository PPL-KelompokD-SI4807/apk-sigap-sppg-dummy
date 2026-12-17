<?php

namespace App\Services\Ai\Llm;

/** Konteks satu pengiriman Chat Completions: alamat, body, timeout per panggilan, dan tenggat anggaran waktu. */
final class KonteksPengirimanLlm
{
    /** @param array<string, mixed> $body */
    public function __construct(
        public readonly string $url,
        public readonly array $body,
        public readonly int $perCall,
        public readonly float $deadline,
    ) {}
}
