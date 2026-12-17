<?php

namespace App\Services\Notification;

/** Konteks satu event domain yang dipetakan menjadi notifikasi. */
final class KonteksEvent
{
    /** @param array<string, mixed> $p properti publik event */
    public function __construct(
        public readonly string $name,
        public readonly int $sppgId,
        public readonly array $p,
    ) {}
}
