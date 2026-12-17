<?php

namespace App\Services\Notification;

/** Isi satu pesan event: konteks event, kunci dedup, dan HTML pesan. */
final class IsiPesanEvent
{
    public readonly KonteksEvent $konteks;

    public readonly string $dedupKey;

    public readonly string $html;

    public function __construct(KonteksEvent $konteks, string $dedupKey, string $html)
    {
        $this->konteks = $konteks;
        $this->dedupKey = $dedupKey;
        $this->html = $html;
    }

    public function namaEvent(): string
    {
        return $this->konteks->name;
    }

    public function tipe(): string
    {
        return $this->konteks->name;
    }

    public function sppgId(): int
    {
        return $this->konteks->sppgId;
    }

    public function fallbackAdmin(): bool
    {
        return in_array($this->konteks->name, DomainEventNotifications::FALLBACK_ADMIN, true);
    }
}
