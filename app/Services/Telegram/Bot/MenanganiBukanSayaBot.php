<?php

namespace App\Services\Telegram\Bot;

use App\Services\Auth\MasukWebService;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Callback tombol bukan saya untuk masuk web dan notifikasi login.
 *
 * Diekstrak verbatim dari BotCallbackHandler (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai BotCallbackHandler dan urutan/logika di dalamnya tidak diubah.
 */
trait MenanganiBukanSayaBot
{
    /** Pesan kode diganti teks netral (kode dan tombol hilang dari chat); callback dijawab tepat sekali. */
    private function bukanSayaWeb(KonteksCallback $konteks): void
    {
        $status = $konteks->chatId === $konteks->fromId ? $this->masukWeb->bukanSaya($konteks->data, $konteks->fromId) : null;

        if ($status === null) {
            RateLimiter::hit('tg:cbgagal:'.$konteks->fromId, 60);
            $this->jawab($konteks->id, self::TIDAK_BERLAKU);

            return;
        }

        $teks = match ($status) {
            MasukWebService::BUKAN_SAYA_DIBATALKAN => self::BUKAN_SAYA_DIBATALKAN,
            MasukWebService::BUKAN_SAYA_SESI_DICABUT => self::BUKAN_SAYA_SESI_DICABUT,
            MasukWebService::BUKAN_SAYA_SUDAH_DIPAKAI => self::BUKAN_SAYA_SUDAH_DIPAKAI,
            default => self::BUKAN_SAYA_TIDAK_BERLAKU,
        };

        $this->jawab($konteks->id, match ($status) {
            MasukWebService::BUKAN_SAYA_DIBATALKAN => 'Permintaan masuk web dibatalkan.',
            MasukWebService::BUKAN_SAYA_SESI_DICABUT => 'Semua sesi web dikeluarkan.',
            default => null,
        });
        $this->netralkan($konteks->chatId, $konteks->messageId, $teks, in_array($status, [MasukWebService::BUKAN_SAYA_DIBATALKAN, MasukWebService::BUKAN_SAYA_SESI_DICABUT], true) ? $this->tombolGantiSandi() : null);
    }

    /**
     * R04-4 (#88): notifikasi login web sukses. Semua kegagalan (data palsu, akun Telegram lain, sudah dipakai,
     * kedaluwarsa) dijawab seragam TIDAK_BERLAKU tanpa mengubah pesan; sukses -> pesan diganti teks netral + tombol
     * web_app ke layar ganti password Mini App.
     */
    private function bukanSayaLogin(KonteksCallback $konteks): void
    {
        $status = $konteks->chatId === $konteks->fromId ? $this->masukWeb->bukanSayaLogin($konteks->data, $konteks->fromId) : null;

        if ($status === null) {
            RateLimiter::hit('tg:cbgagal:'.$konteks->fromId, 60);
            $this->jawab($konteks->id, self::TIDAK_BERLAKU);

            return;
        }

        $this->jawab($konteks->id, 'Semua sesi web dikeluarkan.');
        $this->netralkan($konteks->chatId, $konteks->messageId, self::BUKAN_SAYA_SESI_DICABUT, $this->tombolGantiSandi());
    }
}
