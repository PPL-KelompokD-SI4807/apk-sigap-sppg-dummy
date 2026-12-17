<?php

namespace App\Services\Ai\Llm;

/** Inti galat LLM yang aman dicatat: pesan sistem, kategori stabil, status HTTP, dan kode detail buatan sistem. */
final class IntiGalatLlm
{
    public function __construct(
        public readonly string $message = 'Layanan LLM tidak tersedia.',
        public readonly string $category = LlmException::TIDAK_TERSEDIA,
        public readonly ?int $status = null,
        public readonly ?string $detail = null,
    ) {}
}
