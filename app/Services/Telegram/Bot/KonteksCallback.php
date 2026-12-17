<?php

namespace App\Services\Telegram\Bot;

use App\Models\BotAksi;
use App\Models\User;

/**
 * Konteks satu callback_query Telegram yang sudah lolos bentuk dasar: dari manusia, di chat pribadi.
 *
 * Isi callback_data ($data) TIDAK pernah menjadi sumber hak akses; ia hanya diteruskan ke pemeriksa
 * MAC/token masing-masing jalur. Kelas ini hanya mengelompokkan parameter konteks yang selalu
 * berjalan bersama (id callback, data, pengirim, chat, pesan asal), lalu dilengkapi pengguna dan
 * baris aksi sesudah keduanya tervalidasi.
 */
final class KonteksCallback
{
    public readonly ?string $id;

    public readonly mixed $data;

    public readonly int $fromId;

    public readonly int $chatId;

    public readonly ?int $messageId;

    /** Pengguna pemilik callback, diisi denganPenggunaAksi() sesudah baris aksi dan ikatannya sah. */
    public ?User $user = null;

    /** Baris aksi callback yang sudah sah, diisi denganPenggunaAksi(). */
    public ?BotAksi $aksi = null;

    public function __construct(?string $id, mixed $data, int $fromId, int $chatId, ?int $messageId)
    {
        $this->id = $id;
        $this->data = $data;
        $this->fromId = $fromId;
        $this->chatId = $chatId;
        $this->messageId = $messageId;
    }

    /**
     * Konteks dari objek CallbackQuery Telegram, atau null bila bukan callback manusia di chat pribadi
     * (pemanggil cukup menghentikan indikator tunggu).
     *
     * @param  array<string, mixed>  $query
     */
    public static function dariQuery(array $query): ?self
    {
        ['from' => $from, 'message' => $message] = $query + ['from' => null, 'message' => null];
        ['id' => $fromId, 'is_bot' => $isBot] = self::subArray($from) + ['id' => null, 'is_bot' => null];
        ['chat' => $chat, 'message_id' => $messageId] = self::subArray($message) + ['chat' => null, 'message_id' => null];
        $chat = self::subArray($chat);
        ['id' => $chatId, 'type' => $chatType] = $chat + ['id' => null, 'type' => null];

        if (! is_int($fromId) || $isBot === true || ! is_int($chatId) || $chatType !== 'private') {
            return null;
        }

        ['id' => $id, 'data' => $data] = $query + ['id' => null, 'data' => null];

        return new self(is_string($id) ? $id : null, $data, $fromId, $chatId, is_int($messageId) ? $messageId : null);
    }

    /** Sub-array objek CallbackQuery; bentuk lain dianggap kosong (fail closed di pemeriksaan berikutnya). */
    private static function subArray(mixed $nilai): array
    {
        return is_array($nilai) ? $nilai : [];
    }

    /** Salinan konteks yang dilengkapi pengguna dan baris aksi yang sudah tervalidasi. */
    public function denganPenggunaAksi(User $user, BotAksi $aksi): self
    {
        if ($this->user !== null || $this->aksi !== null) {
            throw new \LogicException('Konteks callback sudah dilengkapi pengguna dan aksi.');
        }

        $baru = clone $this;
        $baru->user = $user;
        $baru->aksi = $aksi;

        return $baru;
    }

    /** Pengguna tervalidasi; hanya boleh dipanggil pada konteks hasil denganPenggunaAksi(). */
    public function pengguna(): User
    {
        if ($this->user === null) {
            throw new \LogicException('Konteks callback belum dilengkapi pengguna tervalidasi.');
        }

        return $this->user;
    }

    /** Baris aksi tervalidasi; hanya boleh dipanggil pada konteks hasil denganPenggunaAksi(). */
    public function aksiToken(): BotAksi
    {
        if ($this->aksi === null) {
            throw new \LogicException('Konteks callback belum dilengkapi aksi tervalidasi.');
        }

        return $this->aksi;
    }
}
