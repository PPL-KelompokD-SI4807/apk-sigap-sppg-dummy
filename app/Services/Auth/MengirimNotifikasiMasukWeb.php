<?php

namespace App\Services\Auth;

use App\Models\TantanganToken;
use App\Models\User;
use App\Services\Telegram\TelegramApiException;
use Illuminate\Support\Facades\Log;
use Throwable;

use function Illuminate\Support\defer;

/**
 * Pengiriman kode dan notifikasi login web lewat bot setelah transaksi selesai.
 *
 * Diekstrak verbatim dari MasukWebService (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai MasukWebService dan urutan/logika di dalamnya tidak diubah.
 */
trait MengirimNotifikasiMasukWeb
{
    private function kirimKodeNanti(User $user, TantanganToken $tantangan, string $kode, ?string $label): void
    {
        $chatId = (int) $user->telegram_id;
        $tantanganId = $tantangan->id;
        $kirimUlang = $tantangan->kirim_ulang;
        $teks = $this->teksKode($kode, $label);

        defer(function () use ($user, $chatId, $tantanganId, $kirimUlang, $teks): void {
            try {
                $this->bot->sendMessage($chatId, $teks, [
                    'protect_content' => true,
                    'reply_markup' => ['inline_keyboard' => [[
                        ['text' => 'Bukan saya', 'callback_data' => self::dataBukanSaya($tantanganId, $chatId)],
                    ]]],
                ]);
            } catch (Throwable $e) {
                TantanganToken::query()->whereKey($tantanganId)->update(['hangus_pada' => now(), 'payload' => null]);
                Log::warning('auth.web: gagal mengirim kode lewat bot.', [
                    'user_id' => $user->getKey(),
                    'kode_galat' => $e instanceof TelegramApiException ? $e->errorCode : null,
                ]);
                AuditAuth::catat($user, AuditAuth::WEB_KODE_GAGAL_KIRIM, ['kirim_ulang' => $kirimUlang]);

                return;
            }

            AuditAuth::catat($user, AuditAuth::WEB_KODE_DIKIRIM, ['kirim_ulang' => $kirimUlang]);
        });
    }

    private function kabariLoginNanti(User $user, ?string $label, bool $browserTepercaya = false): void
    {
        if ($user->telegram_id === null) {
            return;
        }

        $chatId = (int) $user->telegram_id;
        $jam = self::jamBukanSaya();
        $teks = ($browserTepercaya ? 'Login web SiGAP SPPG dari browser tepercaya (tanpa kode) berhasil: ' : 'Login web SiGAP SPPG berhasil dari ')
            .self::label($label).' pada '.self::waktuWib().".\n\n"
            ."Bukan Anda? Tekan \"Bukan saya\" (berlaku {$jam} jam) untuk mengeluarkan SEMUA sesi web akun Anda dan mencabut "
            .'browser tepercaya, lalu segera ganti password lewat Mini App SiGAP dan hubungi Admin.';

        defer(function () use ($user, $chatId, $teks): void {
            // R04-4 (#88): token tombol sekali pakai + kedaluwarsa (baris tantangan_tokens, tanpa kode).
            $token = $this->buatTokenBukanSaya($user);

            try {
                $this->bot->sendMessage($chatId, $teks, [
                    'reply_markup' => ['inline_keyboard' => [[
                        ['text' => 'Bukan saya', 'callback_data' => self::dataBukanSayaLogin($token->id, $chatId)],
                    ]]],
                ]);
            } catch (Throwable $e) {
                TantanganToken::query()->whereKey($token->id)->update(['hangus_pada' => now()]);
                Log::warning('auth.web: gagal mengirim notifikasi login web.', [
                    'user_id' => $user->getKey(),
                    'kode_galat' => $e instanceof TelegramApiException ? $e->errorCode : null,
                ]);
            }
        });
    }

    private function buatTokenBukanSaya(User $user): TantanganToken
    {
        $token = new TantanganToken;
        $token->forceFill([
            'id' => $token->newUniqueId(),
            'user_id' => $user->getKey(),
            'personal_access_token_id' => null,
            'tujuan' => TantanganToken::TUJUAN_BUKAN_SAYA_WEB,
            // Tidak ada kode/perangkat: hash acak agar kolom wajib terisi tanpa nilai yang dapat dicocokkan.
            'device_hash' => hash('sha256', random_bytes(32)),
            'kode_hash' => hash('sha256', random_bytes(32)),
            'percobaan' => 0,
            'kirim_ulang' => 0,
            'terkirim_pada' => now(),
            'kedaluwarsa_pada' => now()->addHours(self::jamBukanSaya()),
            'payload' => null,
        ])->save();

        return $token;
    }

    private function teksKode(string $kode, ?string $label): string
    {
        $menit = max(1, (int) config('kredensial.token.berlaku_menit', 5));
        $domain = SesiWeb::originDiizinkan() ?? 'situs resmi SiGAP';

        return "Kode MASUK WEB SiGAP: {$kode}\n\n"
            .'Ada permintaan masuk ke SiGAP lewat browser ('.self::label($label).') pada '.self::waktuWib().".\n"
            ."Masukkan kode ini HANYA di {$domain}. Berlaku {$menit} menit dan hanya sekali pakai.\n"
            ."Jangan berikan kode ini kepada siapa pun, termasuk Admin.\n\n"
            .'Bukan Anda yang mencoba masuk? Tekan "Bukan saya" (semua sesi web akun Anda ikut dikeluarkan), lalu segera ubah password lewat Mini App SiGAP dan hubungi Admin.';
    }

    private static function label(?string $label): string
    {
        $label = $label === null ? '' : trim($label);

        return $label === '' ? 'Browser' : $label;
    }

    private static function waktuWib(): string
    {
        return now()->copy()->setTimezone('Asia/Jakarta')->format('d-m-Y H.i').' WIB';
    }
}
