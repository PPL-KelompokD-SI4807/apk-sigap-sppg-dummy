<?php

namespace App\Services\Telegram\Bot;

use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramUpdateHandler;
use Illuminate\Support\Facades\Log;

/**
 * Penampilan layar bot: jawab callback, edit/kirim pesan, dan tombol buka aplikasi.
 *
 * Diekstrak verbatim dari BotCallbackHandler (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai BotCallbackHandler dan urutan/logika di dalamnya tidak diubah.
 */
trait MenampilkanLayarBot
{
    /**
     * Ganti pesan asal (yang mungkin berisi data lama) dengan teks netral TANPA keyboard dan tanpa data. Bila edit
     * gagal (pesan terlalu lama/dihapus) tidak ada pesan data baru yang dikirim; hanya galat dicatat (kode saja).
     * $markup (R04-4) = keyboard pengganti tanpa data (mis. tombol web_app ganti password); null = keyboard dihapus.
     *
     * @param  array<string, mixed>|null  $markup
     */
    private function netralkan(int $chatId, ?int $messageId, string $teks, ?array $markup = null): void
    {
        if ($messageId === null) {
            return;
        }

        try {
            $this->bot->editMessageText($chatId, $messageId, $teks, array_filter(['reply_markup' => $markup]));
        } catch (TelegramApiException $e) {
            Log::info('bot.netralkan_gagal', ['kode' => $e->errorCode]);
        }
    }

    // ------------------------------------------------------------------ login web "Bukan saya" (R04-2)

    /** @return array<string, mixed>|null tombol web_app "Ganti password di Mini App" (null bila URL Mini App bukan HTTPS) */
    private function tombolGantiSandi(): ?array
    {
        return TelegramBotService::inlineKeyboard([
            TelegramBotService::webAppButton('Ganti password di Mini App', $this->bot->miniAppUrl(['r' => '/password'], '/password')),
        ]);
    }

    // ------------------------------------------------------------------ aksi tulis (R-02 PR-3)

    private function jawab(?string $id, ?string $teks = null, bool $alert = false): void
    {
        if ($id === null) {
            return;
        }

        try {
            $this->bot->answerCallbackQuery($id, $teks, $alert);
        } catch (TelegramApiException $e) {
            Log::warning('telegram.callback_gagal', ['galat' => $e->getMessage()]);
        }
    }

    /**
     * Ubah pesan asal bila ada. "message is not modified" (isi identik, mis. Segarkan tanpa perubahan) diabaikan:
     * callback sudah dijawab, JANGAN kirim pesan baru. Galat edit lain (pesan terlalu lama/tidak ditemukan) -> pesan baru.
     * Log hanya memuat kode galat, tidak pernah isi layar. Mengembalikan cara layar ditampilkan (TAMPIL_*).
     */
    private function tampilkan(int $chatId, ?int $messageId, BotLayar $layar): string
    {
        if ($messageId !== null) {
            try {
                $this->bot->editMessageText($chatId, $messageId, $layar->teks, array_filter([
                    'parse_mode' => $layar->html ? TelegramBotService::PARSE_HTML : null,
                    'reply_markup' => $layar->markup,
                ]));

                return self::TAMPIL_EDIT;
            } catch (TelegramApiException $e) {
                if ($e->isMessageNotModified()) {
                    Log::info('bot.edit_tidak_berubah', ['kode' => $e->errorCode]);

                    return self::TAMPIL_TIDAK_BERUBAH;
                }

                Log::warning('bot.edit_gagal', ['kode' => $e->errorCode]);
            }
        }

        $this->kirim($chatId, $layar);

        return self::TAMPIL_KIRIM;
    }

    /**
     * Kirim pesan berisi rahasia (terlindungi). True bila diterima Telegram. Log hanya kode galat; isi pesan TIDAK PERNAH
     * dicatat (pesan exception Telegram tidak memuat teks yang dikirim, tetapi tetap tidak di-log di sini).
     */
    private function kirimRahasia(int $chatId, BotLayar $layar): bool
    {
        try {
            $this->bot->sendMessage($chatId, $layar->teks, array_filter([
                'parse_mode' => $layar->html ? TelegramBotService::PARSE_HTML : null,
                'protect_content' => true,
            ]));

            return true;
        } catch (TelegramApiException $e) {
            Log::warning('telegram.rahasia_gagal', ['kode' => $e->errorCode]);
        } catch (\Throwable $e) {
            BotGalat::catat($e, 'kirim_rahasia');
        }

        return false;
    }

    private function kirim(int $chatId, BotLayar $layar): void
    {
        try {
            $this->bot->sendMessage($chatId, $layar->teks, array_filter([
                'parse_mode' => $layar->html ? TelegramBotService::PARSE_HTML : null,
                'reply_markup' => $layar->markup,
                'protect_content' => $layar->lindungi ?: null,
            ]));
        } catch (TelegramApiException $e) {
            Log::warning('telegram.balasan_gagal', ['kode' => $e->errorCode, 'galat' => $e->getMessage()]);
        }
    }

    /** @return array{inline_keyboard: list<list<array<string, mixed>>>}|null */
    private function bukaAplikasi(): ?array
    {
        return TelegramBotService::inlineKeyboard([TelegramBotService::webAppButton(TelegramUpdateHandler::LABEL_MASUK, $this->bot->miniAppUrl())]);
    }
}
