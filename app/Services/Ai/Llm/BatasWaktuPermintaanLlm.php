<?php

namespace App\Services\Ai\Llm;

/** Batas waktu permintaan LLM: timeout per panggilan, timeout koneksi, dan anggaran waktu per pesan. */
final class BatasWaktuPermintaanLlm
{
    public function __construct(
        public readonly int $timeout = 20,
        public readonly int $connectTimeout = 5,
        public readonly int $timeBudgetSeconds = 25,
    ) {}

    /** @param array<string, mixed> $c bagian config penyedia (ai.openai_compat) */
    public static function dariConfig(array $c, int $timeBudgetSeconds = 25): self
    {
        return new self(
            timeout: max(1, (int) ($c['timeout'] ?? 20)),
            connectTimeout: max(1, (int) ($c['connect_timeout'] ?? 5)),
            timeBudgetSeconds: max(1, $timeBudgetSeconds),
        );
    }
}
