<?php

namespace App\Services\Ai\Llm;

/** Jenis batas laju penyedia (kosakata tetap LlmException::BATAS_*) dan jeda coba lagi yang diminta penyedia. */
final class BatasLajuLlm
{
    public function __construct(
        public readonly ?string $batas = null,
        public readonly ?float $retryAfter = null,
    ) {}
}
