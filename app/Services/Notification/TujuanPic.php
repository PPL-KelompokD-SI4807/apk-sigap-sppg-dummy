<?php

namespace App\Services\Notification;

/** Tujuan PIC titik layanan: chat id PIC dan apakah pesan dikirim ke PIC (bukan Kepala SPPG). */
final class TujuanPic
{
    public readonly ?int $chatId;

    public readonly bool $kePic;

    public function __construct(?int $chatId, bool $kePic)
    {
        $this->chatId = $chatId;
        $this->kePic = $kePic;
    }
}
