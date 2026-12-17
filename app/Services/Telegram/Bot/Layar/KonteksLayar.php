<?php

namespace App\Services\Telegram\Bot\Layar;

use App\Models\User;
use App\Services\Telegram\Bot\BotLayarRegistry;
use App\Services\Telegram\Bot\BotNavCodec;

/**
 * Konteks render satu layar baca: chat tujuan, telegram_id pemilik tombol, catatan opsional, dan halaman
 * (indeks 0; layar berdaftar memakai id berakhiran 2-4 untuk halaman ke-2 sampai ke-4, lihat BotLayarRegistry::pecahId).
 * Pengguna dan SPPG efektif ditempelkan lewat untuk() saat layar disusun, agar tombol navigasi dan kaki
 * layar selalu menunjuk SPPG yang sama dengan isi layar.
 */
final class KonteksLayar
{
    /** Halaman daftar yang sedang ditampilkan (indeks 0). */
    public int $halaman = 0;

    /** Pengguna yang sedang membuka layar (diisi untuk()). */
    public ?User $user = null;

    /** SPPG efektif layar ini (diisi untuk()). */
    public ?int $sppgId = null;

    public function __construct(
        public readonly int $chatId,
        public readonly int $telegramId,
        public readonly ?string $catatan = null,
    ) {}

    public function denganHalaman(int $halaman): self
    {
        $baru = $this->salin();
        $baru->halaman = max(0, $halaman);

        return $baru;
    }

    /** Salinan konteks untuk pengguna dan SPPG efektif yang sedang membuka layar. */
    public function untuk(User $user, ?int $sppgId): self
    {
        $baru = $this->salin();
        $baru->user = $user;
        $baru->sppgId = $sppgId;

        return $baru;
    }

    private function salin(): self
    {
        $baru = new self($this->chatId, $this->telegramId, $this->catatan);
        $baru->halaman = $this->halaman;
        $baru->user = $this->user;
        $baru->sppgId = $this->sppgId;

        return $baru;
    }

    /**
     * Tombol navigasi `n1` milik pengguna ini. Tidak memberi hak apa pun: tujuan diperiksa ulang saat diklik.
     *
     * @return array{text: string, callback_data: string}
     */
    public function tombol(string $label, string $layar, ?int $sppgId): array
    {
        return BotNavCodec::tombol($label, $layar, $sppgId, $this->telegramId);
    }

    /**
     * Tombol ke halaman tertentu dari layar $layar (id dasar), halaman 0 = id dasar.
     * SPPG tujuan diambil dari konteks (untuk()), sama dengan SPPG isi layar.
     *
     * @return array{text: string, callback_data: string}
     */
    public function tombolHalaman(string $label, string $layar, int $halaman): array
    {
        return $this->tombol($label, BotLayarRegistry::idHalaman($layar, $halaman), $this->sppgId);
    }
}
