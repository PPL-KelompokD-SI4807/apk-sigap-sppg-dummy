<?php

namespace App\Services\Ai;

use App\Models\AiDraft;

/**
 * Balasan Agen AI. `text` = teks POLOS (dikirim tanpa parse_mode sehingga tidak dirender
 * sebagai HTML/Markdown). `drafts` = draf yang perlu dikonfirmasi lewat tombol Mini App.
 * `fallback` = AI gagal/tidak tersedia -> bot menawarkan formulir manual.
 * `mediaTerkirim` = gambar pesan ini benar-benar dikirim ke penyedia (vision/model) -> pemberitahuan privasi boleh dicatat.
 * `tunda` = bukan balasan akhir: pesan diproses ulang nanti (429 token per menit, lihat TundaAi); `text` tidak dikirim.
 */
final class AiReply
{
    public readonly string $text;

    /** @var list<AiDraft> */
    public readonly array $drafts;

    public readonly bool $fallback;

    public readonly ?int $interactionId;

    public readonly bool $mediaTerkirim;

    public readonly ?TundaAi $tunda;

    /**
     * @param  list<AiDraft>  $drafts
     */
    public function __construct(
        string $text,
        array $drafts = [],
        bool $fallback = false,
        ?int $interactionId = null,
        bool $mediaTerkirim = false,
        ?TundaAi $tunda = null,
    ) {
        $this->text = $text;
        $this->drafts = $drafts;
        $this->fallback = $fallback;
        $this->interactionId = $interactionId;
        $this->mediaTerkirim = $mediaTerkirim;
        $this->tunda = $tunda;
    }

    /** Salinan balasan yang menandai media pesan ini benar-benar terkirim ke penyedia. */
    public function denganMediaTerkirim(): self
    {
        return new self($this->text, $this->drafts, $this->fallback, $this->interactionId, true, $this->tunda);
    }
}
