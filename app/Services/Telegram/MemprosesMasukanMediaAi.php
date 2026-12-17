<?php

namespace App\Services\Telegram;

use App\Models\User;
use App\Services\Ai\AiInput;
use App\Services\Ai\AiReply;
use App\Services\Ai\Foto\FotoChatDitolak;
use App\Services\Ai\Speech\SpeechToTextException;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Pembangunan masukan AI dari teks, foto, dan suara (album, privasi, unduh, STT).
 *
 * Diekstrak verbatim dari AiChatHandler (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai AiChatHandler dan urutan/logika di dalamnya tidak diubah.
 */
trait MemprosesMasukanMediaAi
{
    /**
     * @param  array<string, mixed>  $message
     * @return AiInput|AiReply|string AiInput, atau balasan langsung (string = galat ramah; AiReply = dengan tombol formulir)
     */
    public function buildInput(array $message, ?int $userId = null): AiInput|AiReply|string
    {
        ['caption' => $captionMentah, 'photo' => $photo, 'voice' => $voice, 'text' => $text] = $message
            + ['caption' => null, 'photo' => null, 'voice' => null, 'text' => null];
        $caption = is_string($captionMentah) ? $captionMentah : '';

        if (is_array($photo)) {
            return $this->photoInput($photo, $caption, $userId);
        }

        if (is_array($voice)) {
            return $this->voiceInput($voice, $userId);
        }

        return AiInput::text(is_string($text) ? $text : '');
    }

    /**
     * True = foto pertama media group (penanda baru dibuat), false = foto berikutnya (lewati), null = bukan album.
     * Penanda per pengguna + id grup (di-hash), TTL pendek (ai.input.album_ttl_seconds).
     *
     * @param  array<string, mixed>  $message
     */
    private function kunciAlbum(array $message, User $user): ?bool
    {
        ['media_group_id' => $grup] = $message + ['media_group_id' => null];

        if (! is_string($grup) && ! is_int($grup)) {
            return null;
        }

        $ttl = max(10, (int) config('ai.input.album_ttl_seconds', 120));

        return Cache::add('ai:album:'.$user->getKey().':'.hash('sha256', (string) $grup), 1, $ttl);
    }

    /**
     * Tempel pemberitahuan privasi pihak ketiga SEKALI per pengguna (penanda Cache). Dipanggil hanya setelah media
     * benar-benar dikirim/akan dikirim ke penyedia (foto: setelah agen mengirim gambar; suara: tepat sebelum STT).
     */
    private function beriTahuPrivasi(?int $userId): void
    {
        if ($userId === null) {
            return;
        }

        $hari = max(1, (int) config('ai.input.privasi_ttl_days', 365));

        if (Cache::add('ai:privasi:'.$userId, 1, now()->addDays($hari))) {
            $this->awalan[] = self::PESAN_PRIVASI;
        }
    }

    /** @param list<array<string, mixed>> $sizes */
    private function photoInput(array $sizes, string $caption, ?int $userId = null): AiInput|AiReply|string
    {
        // D6: model vision belum dikonfigurasi -> balas ramah SEBELUM mengunduh foto.
        if (! $this->agent->acceptsImages()) {
            return new AiReply('Membaca foto belum didukung. Silakan ketik isi nota/surat jalan, atau isi lewat formulir di Mini App.', fallback: true);
        }

        $maks = (int) config('ai.input.photo_max_bytes', 5 * 1024 * 1024);
        $candidates = $this->kandidatFoto($sizes, $maks);

        if ($candidates === []) {
            Log::info('ai.foto_ditolak', ['user_id' => $userId, 'alasan' => FotoChatDitolak::TERLALU_BESAR, 'tahap' => 'metadata']);

            return new AiReply(FotoChatDitolak::terlaluBesar()->getMessage(), fallback: true);
        }

        [$binary, $galatUnduh] = $this->unduhFoto($this->pilihUkuran($candidates), $maks);

        if ($galatUnduh !== null) {
            return $galatUnduh;
        }

        $hasil = $this->prosesFoto($binary, $caption, $userId);
        // Foto asli tidak disimpan: hanya hasil encode ulang yang diteruskan (di memori job).
        unset($binary);

        return $hasil;
    }

    /**
     * Ukuran foto yang file_id-nya sah dan file_size metadata-nya tidak melewati batas unduh.
     *
     * @param  list<array<string, mixed>>  $sizes
     * @return list<array<string, mixed>>
     */
    private function kandidatFoto(array $sizes, int $maks): array
    {
        return array_values(array_filter($sizes, function (mixed $ukuran) use ($maks): bool {
            if (! is_array($ukuran)) {
                return false;
            }

            ['file_id' => $fileId, 'file_size' => $fileSize] = $ukuran + ['file_id' => null, 'file_size' => null];

            return is_string($fileId) && ($fileSize === null || (int) $fileSize <= $maks);
        }));
    }

    /**
     * Unduh ukuran foto terpilih.
     *
     * @param  array<string, mixed>  $pilihan
     * @return array{0: string, 1: AiReply|string|null} binary foto, atau galat ramah bila unduhan gagal
     *                                                  (terlalu besar / galat Telegram)
     */
    private function unduhFoto(array $pilihan, int $maks): array
    {
        ['file_id' => $fileId] = $pilihan + ['file_id' => null];

        try {
            return [$this->bot->downloadFile((string) $fileId, $maks), null];
        } catch (TelegramApiException $e) {
            Log::warning('telegram.unduh_foto_gagal', ['kode' => $e->errorCode]);

            return ['', $e->errorCode === 413
                ? new AiReply(FotoChatDitolak::terlaluBesar()->getMessage(), fallback: true)
                : 'Foto tidak dapat diunduh. Coba kirim ulang.'];
        }
    }

    /** Encode ulang foto terunduh menjadi masukan AI; AiReply bila foto ditolak pemrosesan. */
    private function prosesFoto(string $binary, string $caption, ?int $userId): AiInput|AiReply
    {
        $ukuran = strlen($binary);

        try {
            $siap = $this->foto->proses($binary);
        } catch (FotoChatDitolak $e) {
            Log::info('ai.foto_ditolak', ['user_id' => $userId, 'alasan' => $e->alasan, 'ukuran' => $ukuran]);

            return new AiReply($e->getMessage(), fallback: true);
        } finally {
            unset($binary);
        }

        Log::info('ai.foto_chat', ['user_id' => $userId] + $siap->konteksLog());
        $this->fotoSiapDikirim = $userId !== null;

        return AiInput::photo([$siap->gambar()], $caption);
    }

    /**
     * Ukuran terkecil yang sisi terpanjangnya sudah >= photo_max_side_px (hemat unduhan; server tetap memperkecil ke
     * ~1280 px), selain itu yang terbesar (file_size, lalu dimensi).
     *
     * @param  non-empty-list<array<string, mixed>>  $candidates
     * @return array<string, mixed>
     */
    private function pilihUkuran(array $candidates): array
    {
        $target = (int) config('ai.input.photo_max_side_px', 1280);
        $cukup = array_values(array_filter($candidates, fn (array $ukuran): bool => $this->sisiFoto($ukuran) >= $target));

        if ($cukup !== []) {
            usort($cukup, fn (array $satu, array $lain): int => $this->sisiFoto($satu) <=> $this->sisiFoto($lain));

            return $cukup[0];
        }

        usort($candidates, fn (array $satu, array $lain): int => $this->kunciUkuranFoto($lain) <=> $this->kunciUkuranFoto($satu));

        return $candidates[0];
    }

    /** @param array<string, mixed> $ukuran */
    private function sisiFoto(array $ukuran): int
    {
        ['width' => $lebar, 'height' => $tinggi] = $ukuran + ['width' => null, 'height' => null];

        return max((int) $lebar, (int) $tinggi);
    }

    /**
     * Kunci urut ukuran foto terbesar: file_size metadata, lalu sisi terpanjang.
     *
     * @param  array<string, mixed>  $ukuran
     * @return array{0: int, 1: int}
     */
    private function kunciUkuranFoto(array $ukuran): array
    {
        ['file_size' => $fileSize] = $ukuran + ['file_size' => null];

        return [(int) $fileSize, $this->sisiFoto($ukuran)];
    }

    /** @param array<string, mixed> $voice */
    private function voiceInput(array $voice, ?int $userId = null): AiInput|string
    {
        if (! $this->stt->isAvailable()) {
            return 'Pesan suara belum didukung. Silakan ketik pesan atau kirim foto.';
        }

        $durasi = $this->periksaMetadataSuara($voice, $userId);

        if (is_string($durasi)) {
            return $durasi;
        }

        // Biaya STT: kuota detik audio per pengguna per jam (selain AI_RATE_*), dihitung sebelum transkripsi.
        if (! $this->kuotaSuaraTersedia($userId, $durasi)) {
            return 'Kuota pesan suara Anda untuk satu jam ini sudah habis. Silakan ketik permintaan Anda.';
        }

        return $this->transkripSuara($voice, $durasi, $userId);
    }

    /**
     * Periksa metadata suara SEBELUM diunduh/ditranskripsi. Mengembalikan durasi (detik) yang sah,
     * atau pesan galat ramah bila metadata melewati batas / tidak valid.
     *
     * @param  array<string, mixed>  $voice
     */
    private function periksaMetadataSuara(array $voice, ?int $userId): int|string
    {
        ['duration' => $durasiMentah, 'file_size' => $fileSize, 'file_id' => $fileId] = $voice
            + ['duration' => null, 'file_size' => null, 'file_id' => null];
        $durasi = max(0, (int) $durasiMentah);

        if ($durasi > (int) config('ai.input.voice_max_seconds', 120)) {
            Log::info('ai.suara_ditolak', ['user_id' => $userId, 'alasan' => 'terlalu_panjang', 'durasi' => $durasi]);

            return 'Pesan suara terlalu panjang (maksimal 2 menit). Kirim pesan yang lebih pendek atau ketik permintaan Anda.';
        }

        if ((int) $fileSize > (int) config('ai.input.voice_max_bytes', 10 * 1024 * 1024)) {
            return 'Pesan suara terlalu besar. Kirim pesan yang lebih pendek atau ketik permintaan Anda.';
        }

        return is_string($fileId) ? $durasi : 'Pesan suara tidak valid.';
    }

    /** True bila kuota detik STT per jam masih cukup; pemakaian dicatat di sini (sebelum transkripsi). */
    private function kuotaSuaraTersedia(?int $userId, int $durasi): bool
    {
        if ($userId === null) {
            return true;
        }

        $kunci = 'ai:stt:'.$userId;
        $maks = max(1, (int) config('ai.stt.max_detik_per_jam', 600));

        if ((int) RateLimiter::attempts($kunci) + max(1, $durasi) > $maks) {
            return false;
        }

        RateLimiter::increment($kunci, 3600, max(1, $durasi));

        return true;
    }

    /**
     * Unduh lalu transkripsi pesan suara yang metadatanya sudah sah dan kuotanya sudah dicatat.
     *
     * @param  array<string, mixed>  $voice
     */
    private function transkripSuara(array $voice, int $durasi, ?int $userId): AiInput|string
    {
        ['file_id' => $fileId, 'mime_type' => $mimeMentah] = $voice + ['file_id' => null, 'mime_type' => null];

        try {
            $audio = $this->bot->downloadFile((string) $fileId, (int) config('ai.input.voice_max_bytes', 10 * 1024 * 1024));
            $mime = is_string($mimeMentah) && preg_match('#^audio/[a-z0-9.+-]{1,30}$#', $mimeMentah) === 1 ? $mimeMentah : 'audio/ogg';
            // Audio dikirim ke penyedia STT mulai baris berikut: privasi dicatat di sini (bukan sebelum unduh).
            $this->beriTahuPrivasi($userId);
            $transkrip = $this->stt->transcribe($audio, $mime);
            Log::info('ai.suara_chat', ['user_id' => $userId, 'durasi' => $durasi, 'ukuran' => strlen($audio), 'mime' => $mime, 'status' => 'ok']);

            return AiInput::voice($transkrip, $durasi);
        } catch (TelegramApiException $e) {
            Log::warning('telegram.unduh_suara_gagal', ['kode' => $e->errorCode]);

            return 'Pesan suara tidak dapat diunduh. Coba kirim ulang.';
        } catch (SpeechToTextException $e) {
            Log::info('ai.suara_chat', ['user_id' => $userId, 'durasi' => $durasi, 'status' => 'gagal']);

            return $e->getMessage();
        }
    }
}
