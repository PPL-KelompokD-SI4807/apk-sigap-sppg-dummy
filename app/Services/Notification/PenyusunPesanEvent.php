<?php

namespace App\Services\Notification;

use App\Enums\Role;
use App\Services\Telegram\TelegramBotService;
use Illuminate\Support\Carbon;
use Throwable;

/** Helper bersama penyusun pesan event domain: baca properti event defensif + rakit NotificationMessage. */
abstract class PenyusunPesanEvent
{
    protected const RECIPIENTS = DomainEventNotifications::RECIPIENTS;

    protected const FALLBACK_ADMIN = DomainEventNotifications::FALLBACK_ADMIN;

    /** @param array{0: string, 1: string} $tombol [label, path] */
    protected function message(IsiPesanEvent $isi, array $tombol): NotificationMessage
    {
        return (new NotificationMessage($isi))
            ->denganRoles(self::RECIPIENTS[$isi->namaEvent()])
            ->denganTombol($tombol[0], $tombol[1])
            ->denganFallbackAdmin($isi->fallbackAdmin());
    }

    /** PIC terhubung dan tidak dialihkan -> pesan ke PIC; selain itu ke Kepala SPPG. */
    protected function tujuanPic(array $p): TujuanPic
    {
        $picChat = $this->int($p, 'picTelegramChatId', 'pic_telegram_chat_id');
        $dialihkan = (bool) ($p['dialihkanKeKepala'] ?? $p['dialihkan_ke_kepala'] ?? $picChat === null);

        return new TujuanPic($picChat, $picChat !== null && ! $dialihkan);
    }

    /**
     * @param  list<Role>  $roles
     * @return list<Role>
     */
    protected function tanpaInvestor(array $roles): array
    {
        return array_values(array_filter($roles, fn (Role $r) => $r !== Role::Investor));
    }

    protected function e(string $text): string
    {
        return TelegramBotService::escapeHtml($text);
    }

    protected function str(array $p, string ...$keys): string
    {
        foreach ($keys as $key) {
            if (isset($p[$key]) && (is_string($p[$key]) || is_numeric($p[$key]))) {
                return mb_substr((string) $p[$key], 0, 500);
            }
        }

        return '';
    }

    protected function int(array $p, string ...$keys): ?int
    {
        foreach ($keys as $key) {
            if (isset($p[$key]) && is_numeric($p[$key])) {
                return (int) $p[$key];
            }
        }

        return null;
    }

    protected function num(array $p, string ...$keys): string
    {
        foreach ($keys as $key) {
            if (isset($p[$key]) && is_numeric($p[$key])) {
                return $this->fmt($p[$key]);
            }
        }

        return '';
    }

    protected function fmt(mixed $value): string
    {
        if (! is_numeric($value)) {
            return is_scalar($value) ? (string) $value : '-';
        }

        $f = (float) $value;

        if (floor($f) === $f) {
            return number_format($f, 0, ',', '.');
        }

        return rtrim(rtrim(number_format($f, 2, ',', '.'), '0'), ',');
    }

    protected function time(string $iso): string
    {
        try {
            return $iso === '' ? '-' : Carbon::parse($iso)->setTimezone((string) config('operasional.timezone', 'Asia/Jakarta'))->format('H:i');
        } catch (Throwable) {
            return '-';
        }
    }

    protected function today(): string
    {
        return Carbon::now((string) config('operasional.timezone', 'Asia/Jakarta'))->toDateString();
    }

}
