<?php

namespace App\Services\Ai\Llm;

/**
 * Ringkasan galat penyedia yang disaring ketat (pola karakter terbatas; nama tool hanya bila
 * termasuk tool yang dikirim); pesan mentah & failed_generation tidak disimpan.
 */
final class DetailGalatPenyedia
{
    /**
     * @param  string|null  $kode  error.code penyedia (mis. tool_use_failed, rate_limit_exceeded), pola [a-z0-9_.-]
     * @param  string|null  $tipe  error.type penyedia (mis. invalid_request_error), pola sama
     */
    public function __construct(
        public readonly ?string $kode = null,
        public readonly ?string $tipe = null,
        public readonly ?RingkasanToolDitolak $toolDitolak = null,
    ) {}
}
