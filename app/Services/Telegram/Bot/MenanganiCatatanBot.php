<?php

namespace App\Services\Telegram\Bot;

use App\Models\BotAksi;
use App\Models\User;
use App\Services\Telegram\TelegramUpdateHandler;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Balasan catatan keputusan dan pembatalan proses bot.
 *
 * Diekstrak verbatim dari BotCallbackHandler (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai BotCallbackHandler dan urutan/logika di dalamnya tidak diubah.
 */
trait MenanganiCatatanBot
{
    /**
     * Balasan teks pengguna ke pesan ForceReply "alasan penolakan". Mengembalikan true bila pesan ini
     * milik alur catatan (APA PUN hasilnya) sehingga TIDAK boleh diteruskan ke Agen AI. Pemanggil sudah
     * memastikan pengguna aktif; sesi penuh diperiksa ulang di sini.
     *
     * @param  array<string, mixed>  $message
     */
    public function balasanCatatan(User $user, int $chatId, array $message): bool
    {
        $aksi = $this->aksiCatatanBalasan($user, $chatId, $message);

        if ($aksi === null) {
            return false;
        }

        // Terlalu banyak balasan alasan yang gagal: dijawab diam (tetap milik alur ini, tidak ke Agen AI).
        if (RateLimiter::tooManyAttempts($this->kunciGagalCatatan($user), (int) config('telegram.catatan_gagal_rate', 20))) {
            return true;
        }

        if ($this->tanganiTanpaSesiCatatan($user, $aksi) || $this->tanganiJendelaCatatanHabis($user, $aksi)) {
            return true;
        }

        ['text' => $teks] = $message + ['text' => null];

        if (! is_string($teks)) {
            RateLimiter::hit($this->kunciGagalCatatan($user), 60);
            $this->kirim($chatId, new BotLayar('Kirim alasan penolakan sebagai teks, atau ketik /batal.', null, false));

            return true;
        }

        $catatan = $this->catatanTervalidasi($user, $aksi, $teks);

        return $catatan === null || $this->eksekusiCatatan($user, $aksi, $catatan);
    }

    /** Sesi penuh hilang: tutup jendela catatan yang masih terbuka (tanpa menyentuh data bisnis). */
    public function tutupProsesTanpaSesi(User $user): void
    {
        if ($user->telegram_id !== null) {
            $this->aksi->batalkanCatatan((int) $user->telegram_id);
        }
    }

    /** /batal: batalkan jendela catatan yang terbuka. */
    public function batal(User $user, int $chatId): void
    {
        $jumlah = $user->telegram_id === null ? 0 : $this->aksi->batalkanCatatan((int) $user->telegram_id);

        $this->kirim($chatId, new BotLayar($jumlah > 0 ? 'Penolakan dibatalkan. Tidak ada perubahan data.' : 'Tidak ada proses yang perlu dibatalkan.', null, false));
    }

    /**
     * Baris aksi tolak milik balasan ini, atau null bila pesan bukan balasan prompt catatan pengguna ini.
     *
     * @param  array<string, mixed>  $message
     */
    private function aksiCatatanBalasan(User $user, int $chatId, array $message): ?BotAksi
    {
        $replyId = $message['reply_to_message']['message_id'] ?? null;

        if (! is_int($replyId) || $user->telegram_id === null) {
            return null;
        }

        $aksi = $this->aksi->untukPrompt((int) $user->telegram_id, $chatId, $replyId);

        return $aksi === null || (int) $aksi->user_id !== (int) $user->getKey() ? null : $aksi;
    }

    private function kunciGagalCatatan(User $user): string
    {
        return 'tg:catatangagal:'.$user->telegram_id;
    }

    /** True bila sesi penuh tidak ada dan balasan sudah ditangani (jendela ditutup, petunjuk masuk dikirim). */
    private function tanganiTanpaSesiCatatan(User $user, BotAksi $aksi): bool
    {
        if ($this->sesi->punyaSesiPenuh($user)) {
            return false;
        }

        RateLimiter::hit($this->kunciGagalCatatan($user), 60);
        $this->aksi->batalkanCatatan((int) $user->telegram_id);
        $this->kirim((int) $aksi->chat_id, new BotLayar(TelegramUpdateHandler::PERLU_MASUK, $this->bukaAplikasi(), false));
        $this->catat($aksi, $user, 'tanpa_sesi');

        return true;
    }

    /** True bila jendela catatan sudah tidak terbuka dan balasan sudah ditangani. */
    private function tanganiJendelaCatatanHabis(User $user, BotAksi $aksi): bool
    {
        if ($aksi->status === BotAksi::STATUS_MENUNGGU_CATATAN && $aksi->catatan_expires_at !== null && ! $aksi->catatan_expires_at->isPast()) {
            return false;
        }

        RateLimiter::hit($this->kunciGagalCatatan($user), 60);
        $this->kirim((int) $aksi->chat_id, new BotLayar('Waktu membalas alasan penolakan sudah habis. Ketik /menu untuk memulai lagi.', null, false));
        $this->catat($aksi, $user, 'catatan_kedaluwarsa');

        return true;
    }

    /**
     * Hak dihitung ulang lalu isi catatan divalidasi. Mengembalikan catatan yang sah, atau null bila
     * balasan sudah ditangani (ditolak hak / gagal validasi; gagal validasi tidak menghabiskan jendela).
     */
    private function catatanTervalidasi(User $user, BotAksi $aksi, string $teks): ?string
    {
        $tolak = $this->keputusan->periksa($user, $aksi);

        if ($tolak !== null) {
            RateLimiter::hit($this->kunciGagalCatatan($user), 60);
            $this->aksi->batalkanCatatan((int) $user->telegram_id);
            $this->kirim((int) $aksi->chat_id, new BotLayar($tolak === BotKeputusanService::TIDAK_ADA ? 'Data tidak ditemukan atau sudah tidak berlaku.' : self::TIDAK_BERHAK, null, false));
            $this->catat($aksi, $user, $tolak);

            return null;
        }

        ['ok' => $sah, 'pesan' => $pesan, 'catatan' => $catatan] = $this->keputusan->validasiCatatan((string) $aksi->subjek_tipe, $teks) + ['pesan' => null, 'catatan' => null];

        if (! $sah) {
            RateLimiter::hit($this->kunciGagalCatatan($user), 60);
            $this->kirim((int) $aksi->chat_id, new BotLayar((string) $pesan, null, false));

            return null;
        }

        return (string) $catatan;
    }

    /** Klaim jendela catatan secara atomik lalu jalankan keputusan tolak; selalu milik alur ini (true). */
    private function eksekusiCatatan(User $user, BotAksi $aksi, string $catatan): bool
    {
        if (! $this->aksi->klaimCatatan($aksi)) {
            RateLimiter::hit($this->kunciGagalCatatan($user), 60);
            $this->kirim((int) $aksi->chat_id, new BotLayar('Waktu membalas alasan penolakan sudah habis. Ketik /menu untuk memulai lagi.', null, false));
            $this->catat($aksi, $user, 'catatan_kedaluwarsa');

            return true;
        }

        try {
            ['hasil' => $hasil, 'layar' => $layar] = $this->keputusan->putuskan($user, $aksi, 'ditolak', $catatan, (int) $aksi->chat_id);
            $this->aksi->selesai($aksi, $hasil);
            $this->kirim((int) $aksi->chat_id, $layar);
            $this->catat($aksi, $user, $hasil);
        } catch (\Throwable $e) {
            BotGalat::catat($e, 'catatan');
            $this->aksi->selesai($aksi, 'gagal');
            $this->kirim((int) $aksi->chat_id, new BotLayar('Terjadi kesalahan. Ketik /menu untuk memulai lagi.', null, false));
        }

        return true;
    }
}
