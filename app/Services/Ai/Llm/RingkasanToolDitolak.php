<?php

namespace App\Services\Ai\Llm;

/** Ringkasan tool call yang ditolak penyedia (tool_use_failed), sudah disaring ketat. */
final class RingkasanToolDitolak
{
    /**
     * @param  string|null  $tool  nama tool yang ditolak, HANYA bila termasuk tool yang dikirim pada permintaan
     * @param  list<string>  $masalah  kode masalah validasi buatan sistem (tipe, wajib, enum, batas, ...)
     * @param  list<string>  $jalur  JSON pointer argumen yang ditolak (mis. /bahan/0/bahan_baku_id), tanpa nilai
     * @param  array<string, mixed>|null  $argumen  argumen tool dari failed_generation (keluaran model, data TAK
     *                                              tepercaya). TIDAK PERNAH di-log atau dikirim balik; hanya dipakai
     *                                              AiAgentService untuk draf "perlu diperbaiki" lewat pipeline tool biasa.
     */
    public function __construct(
        public readonly ?string $tool = null,
        public readonly array $masalah = [],
        public readonly array $jalur = [],
        public readonly ?array $argumen = null,
    ) {}
}
