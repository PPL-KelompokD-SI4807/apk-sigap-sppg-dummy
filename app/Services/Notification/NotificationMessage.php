<?php

namespace App\Services\Notification;

use App\Enums\Role;

/**
 * Notifikasi bot siap kirim. `html` WAJIB sudah di-escape (TelegramBotService::escapeHtml) untuk
 * setiap bagian dinamis. Penerima = pengguna aktif ber-telegram_id dengan peran $roles di SPPG
 * $sppgId, ditambah $chatIds mentah (mis. PIC titik layanan; tanpa tombol Mini App).
 *
 * Inti pesan lewat konstruktor; penerima/tombol/pelacakan opsional lewat metode dengan*()
 * yang mengembalikan salinan (pesan asal tidak berubah).
 */
final class NotificationMessage
{
    /** @var list<Role> */
    public array $roles = [];

    /** @var list<int> */
    public array $chatIds = [];

    public ?string $buttonLabel = null;

    public ?string $buttonPath = null;

    public bool $fallbackToAdmin = false;

    /** @var array{type: string, id: int}|null pelacakan status kirim (notifikasi_perjalanan / rekap_harian) */
    public ?array $track = null;

    public readonly string $type;

    public readonly string $dedupKey;

    public readonly ?int $sppgId;

    public readonly string $html;

    public function __construct(IsiPesanEvent $isi)
    {
        $this->type = $isi->tipe();
        $this->dedupKey = $isi->dedupKey;
        $this->sppgId = $isi->sppgId();
        $this->html = $isi->html;
    }

    /** @param list<Role> $roles */
    public function denganRoles(array $roles): self
    {
        $salin = clone $this;
        $salin->roles = $roles;

        return $salin;
    }

    /** @param list<int> $chatIds */
    public function denganChatIds(array $chatIds): self
    {
        $salin = clone $this;
        $salin->chatIds = $chatIds;

        return $salin;
    }

    public function denganTombol(string $label, string $path): self
    {
        $salin = clone $this;
        $salin->buttonLabel = $label;
        $salin->buttonPath = $path;

        return $salin;
    }

    public function denganFallbackAdmin(bool $fallback = true): self
    {
        $salin = clone $this;
        $salin->fallbackToAdmin = $fallback;

        return $salin;
    }

    /** @param array{type: string, id: int}|null $track */
    public function denganTrack(?array $track): self
    {
        $salin = clone $this;
        $salin->track = $track;

        return $salin;
    }
}
