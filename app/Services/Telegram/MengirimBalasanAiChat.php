<?php

namespace App\Services\Telegram;

use App\Models\AiDraft;
use App\Models\User;
use App\Services\Ai\AiReply;
use App\Services\Ai\Drafts\GalatDraf;
use App\Services\Telegram\Bot\BotGalat;
use App\Services\Telegram\Bot\BotLayar;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pengiriman balasan AI dan layar konfirmasi draf ke chat.
 *
 * Diekstrak verbatim dari AiChatHandler (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai AiChatHandler dan urutan/logika di dalamnya tidak diubah.
 */
trait MengirimBalasanAiChat
{
    /**
     * @param  ?string  $transkrip  transkrip suara (ditampilkan "Yang saya dengar" di layar konfirmasi; tidak disimpan)
     */
    public function deliver(int $chatId, AiReply $reply, ?User $user = null, ?string $transkrip = null): void
    {
        $buttons = [];
        $layarKonfirmasi = [];
        $lama = 0;

        foreach (array_slice($reply->drafts, 0, self::MAX_DRAFT_BUTTONS) as $draft) {
            // Draf "perlu diperbaiki" (masukan salah): hanya tombol web_app ke formulir draf, tanpa layar konfirmasi,
            // tanpa Lanjutkan dan tanpa tombol pilihan. Pesan teksnya sudah disusun server (AiAgentService).
            if (GalatDraf::ada($draft)) {
                $lama++;
                $buttons[] = TelegramBotService::webAppButton(self::LABEL_PERBAIKI, $this->bot->miniAppUrl(['draft' => $draft->uuid]));

                continue;
            }

            $layar = $this->layarKonfirmasi($chatId, $draft, $user, $transkrip);

            if ($layar !== null) {
                $layarKonfirmasi[] = $layar;

                continue;
            }

            $lama++;
            $label = (string) config("rbac.modules.{$draft->module}.label", $draft->module);
            $buttons[] = TelegramBotService::webAppButton(
                'Periksa & Simpan: '.mb_substr($label, 0, 40),
                $this->bot->miniAppUrl(['draft' => $draft->uuid]),
            );
        }

        if ($reply->fallback || ($lama > 0 && array_filter($buttons) === [])) {
            $buttons[] = TelegramBotService::webAppButton('Buka formulir SiGAP', $this->bot->miniAppUrl());
        }

        $this->send($chatId, $reply->text, TelegramBotService::inlineKeyboard($buttons));

        foreach ($layarKonfirmasi as $layar) {
            try {
                $this->bot->sendMessage($chatId, $layar->teks, array_filter([
                    'parse_mode' => $layar->html ? TelegramBotService::PARSE_HTML : null,
                    'reply_markup' => $layar->markup,
                    'protect_content' => $layar->lindungi ?: null,
                ]));
            } catch (TelegramApiException $e) {
                Log::warning('telegram.konfirmasi_ai_gagal', ['kode' => $e->errorCode]);
            }
        }
    }

    /** Layar konfirmasi chat hanya di chat pribadi pemilik draf; galat -> jalur lama (tombol Mini App). */
    private function layarKonfirmasi(int $chatId, AiDraft $draft, ?User $user, ?string $transkrip): ?BotLayar
    {
        if ($user === null || $user->telegram_id === null || (int) $user->telegram_id !== $chatId) {
            return null;
        }

        try {
            return $this->konfirmasi->layarKonfirmasi($user, $chatId, $draft, $transkrip);
        } catch (Throwable $e) {
            BotGalat::catat($e, 'ai_konfirmasi');

            return null;
        }
    }

    /**
     * Teks polos tanpa parse_mode: isi dari model/pengguna tidak pernah dirender sebagai markup. Pemberitahuan tertunda
     * (album, privasi) ditempel di awal pesan utama berikutnya lalu dikosongkan (satu pesan, tidak diulang).
     */
    private function send(int $chatId, string $text, ?array $markup = null): void
    {
        if ($this->awalan !== []) {
            $text = implode("\n", $this->awalan)."\n\n".$text;
            $this->awalan = [];
        }

        try {
            $this->bot->sendText($chatId, $text, $markup);
        } catch (TelegramApiException $e) {
            Log::warning('telegram.balasan_ai_gagal', ['kode' => $e->errorCode, 'galat' => $e->getMessage()]);
        }
    }

    private function typing(int $chatId): void
    {
        try {
            $this->bot->sendChatAction($chatId);
        } catch (TelegramApiException) {
            // Indikator mengetik bersifat kosmetik.
        }
    }
}
