<?php

namespace App\Services\Telegram;

use App\Enums\JenisInputAi;
use App\Models\TelegramUpdate;
use App\Models\User;
use App\Services\Ai\AiAgentService;
use App\Services\Ai\AiInput;
use App\Services\Ai\AiReply;
use App\Services\Ai\Foto\PraprosesFotoChat;
use App\Services\Ai\Llm\LlmException;
use App\Services\Ai\PercobaanAi;
use App\Services\Ai\Speech\SpeechToTextService;
use App\Services\Ai\TundaAi;
use App\Services\Telegram\Bot\BotAksiAiService;
use Illuminate\Contracts\Cache\Repository;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Pipeline chat -> Agen AI (dijalankan job ProcessAiMessage):
 *   teks  -> AiInput teks;
 *   foto  -> album (media_group_id): hanya foto PERTAMA yang diterima diproses (Cache::add atomik per grup, TTL pendek);
 *            foto berikutnya diabaikan TANPA unduh/LLM/balasan; satu pemberitahuan per grup ditempel di balasan foto
 *            pertama. Penyedia tanpa dukungan gambar (LLM_VISION_MODEL kosong): balasan ramah + tombol formulir TANPA
 *            mengunduh. Batas laju AI dan pelindung token gambar (AI_IMAGE_TOKENS) dicek SEBELUM unduh. Unduh satu
 *            ukuran (<= 5 MB), lalu PraprosesFotoChat: MIME dari isi (JPEG/PNG/WebP), encode ulang JPEG (EXIF/GPS
 *            terbuang, sisi ~1280 px, turun bertahap bila > batas base64). Maks 1 gambar per pesan; caption = teks;
 *   suara -> batas laju AI dicek SEBELUM STT (biaya STT); durasi (metadata Telegram, SEBELUM unduh)/ukuran/kuota detik
 *            STT per jam dicek, lalu SpeechToTextService (Null = "belum didukung") -> transkrip = teks TIDAK tepercaya.
 * Privasi: pada foto/suara PERTAMA yang benar-benar dikirim ke penyedia (foto: AiReply::mediaTerkirim; suara: tepat
 * sebelum STT), satu kalimat pemberitahuan pihak ketiga ditempel di awal balasan (penanda Cache per pengguna; tidak
 * diulang; foto ditolak/gagal unduh/kena batas laju atau pelindung token TIDAK memasang penanda). Juga di /bantuan.
 * Log hanya angka/kode (ukuran, MIME, durasi, status); tidak pernah isi gambar, base64, transkrip, atau token.
 * Balasan: teks POLOS (tanpa parse_mode). Per draf: bila tool-nya dapat dijalankan dari chat, LAYAR KONFIRMASI terpisah
 * (BotAksiAiService: ringkasan server + Lanjutkan/Batal/Ubah; suara: "Yang saya dengar"); selain itu tombol web_app
 * "Periksa & Simpan" (Mini App). Teks/suara "ya/lanjut" tidak pernah menjalankan draf: hanya tombol callback sah.
 * Draf "perlu diperbaiki" (GalatDraf, masukan salah): satu pesan server + tombol web_app "Buka di Mini App" saja.
 */
class AiChatHandler
{
    use MemprosesMasukanMediaAi, MengirimBalasanAiChat;

    public const MAX_DRAFT_BUTTONS = 3;

    public const LABEL_PERBAIKI = 'Buka di Mini App';

    /** Pemberitahuan privasi pihak ketiga (sekali per pengguna). */
    public const PESAN_PRIVASI = 'Foto dan pesan suara diproses penyedia AI pihak ketiga; jangan kirim data pribadi.';

    /** Pemberitahuan album (sekali per media_group_id). */
    public const PESAN_ALBUM = 'Anda mengirim beberapa foto sekaligus. Hanya foto pertama yang diproses; foto lainnya belum diproses. Kirim satu foto per pesan.';

    /** @var list<string> kalimat pemberitahuan yang ditempel di awal pesan balasan berikutnya (album, privasi) */
    private array $awalan = [];

    /** Foto lolos pra-pemrosesan dan diserahkan ke agen; privasi dicatat hanya bila agen benar-benar mengirimnya. */
    private bool $fotoSiapDikirim = false;

    /** Jenis penyelesaian update ini untuk ringkasan akhir (album_dilewati / foto_duplikat / ai). */
    private string $jenisHasil = 'ai';

    /** Jeda tunda (detik) bila pesan ditunda; null = selesai, update diringkas di finally. */
    private ?int $tundaHasil = null;

    /** @var array{interaksi_id?: int|null, teks_vision?: string|null}|null keadaan percobaan sebelumnya (proses ulang) */
    private ?array $keadaanTunda = null;

    /** Hasil baca foto dari percobaan sebelumnya, dipakai ulang tanpa unduh/vision lagi. */
    private ?string $teksVision = null;

    /** Penanda foto yang sedang dipegang update ini, untuk perpanjangan TTL saat ditunda. */
    private ?string $kunciFotoAktif = null;

    public function __construct(
        private readonly TelegramBotService $bot,
        private readonly AiAgentService $agent,
        private readonly SpeechToTextService $stt,
        private readonly BotAksiAiService $konfirmasi,
        private readonly PraprosesFotoChat $foto,
    ) {}

    /**
     * @param  int  $percobaan  percobaan ke-n job ProcessAiMessage (> 1 = proses ulang setelah 429 token per menit)
     * @param  bool  $bolehTunda  429 token per menit boleh ditunda (job di-release) alih-alih dibalas "sedang ramai"
     * @return int|null jeda (detik) bila pesan DITUNDA: job harus di-release; update belum diringkas (payload utuh)
     */
    public function handle(TelegramUpdate $update, User $user, int $percobaan = 1, bool $bolehTunda = false): ?int
    {
        ['message' => $messageMentah] = $update->payload + ['message' => null];
        $message = (array) $messageMentah;
        ['chat' => $chat] = $message + ['chat' => null];
        ['id' => $chatId] = (is_array($chat) ? $chat : []) + ['id' => null];
        $this->resetKeadaanChat();

        try {
            if (! is_int($chatId) || ! $user->canAuthenticate()) {
                return null;
            }

            return $this->prosesChatAi($update, $user, $message, $chatId, $percobaan, $bolehTunda);
        } finally {
            $this->awalan = [];
            $this->fotoSiapDikirim = false;

            // Ditunda: update TIDAK diringkas (payload dibutuhkan proses ulang); diringkas pada percobaan terakhir.
            // Selesai (sukses maupun gagal akhir): keadaan proses ulang & penanda foto dihapus.
            if ($this->tundaHasil === null) {
                TelegramUpdateHandler::finish($update, $this->jenisHasil);
                self::bersihkan((int) $update->id);
            }
        }
    }

    /** Kosongkan keadaan per pesan sebelum pipeline berjalan (instance dapat dipakai ulang job berikutnya). */
    private function resetKeadaanChat(): void
    {
        $this->jenisHasil = 'ai';
        $this->tundaHasil = null;
        $this->keadaanTunda = null;
        $this->teksVision = null;
        $this->kunciFotoAktif = null;
        $this->awalan = [];
        $this->fotoSiapDikirim = false;
    }

    /**
     * Pipeline satu pesan chat ke Agen AI sesudah chat dan pengguna terbukti sah. Urutan saringan
     * (album, foto duplikat, batas laju, anggaran gambar) tidak boleh diubah: semuanya sebelum unduh/STT.
     *
     * @param  array<string, mixed>  $message
     */
    private function prosesChatAi(TelegramUpdate $update, User $user, array $message, int $chatId, int $percobaan, bool $bolehTunda): ?int
    {
        ['photo' => $photo, 'voice' => $voice] = $message + ['photo' => null, 'voice' => null];
        $foto = is_array($photo);
        $suara = is_array($voice);
        $this->siapkanKeadaanProsesUlang($update, $foto, $percobaan);
        [$lanjut, $album] = $this->saringMasukChat($update, $user, $message, $foto, $percobaan);

        if (! $lanjut) {
            return null;
        }

        if (! $this->saringMediaChat($user, $chatId, $suara, $foto, $album)) {
            return null;
        }

        $input = $this->bangunInputAi($message, $user);

        if ($this->kirimInputLangsung($chatId, $input)) {
            return null;
        }

        return $this->jalankanAgen($update, $user, $chatId, $input, $percobaan, $bolehTunda);
    }

    /**
     * Saringan media sesudah saringan masuk: typing, batas laju, pemberitahuan album, anggaran gambar.
     * Urutan tidak boleh diubah: batas laju dan anggaran dicek sebelum unduh/STT.
     */
    private function saringMediaChat(User $user, int $chatId, bool $suara, bool $foto, ?bool $album): bool
    {
        $this->typing($chatId);

        // Batas laju AI berlaku juga untuk biaya unduh foto/STT: dicek sebelum memproses media (tanpa menghitung).
        // Berlaku juga untuk proses ulang (retry tidak menembus batas laju).
        if ($this->batasLajuMediaTercapai($user, $chatId, $suara, $foto)) {
            return false;
        }

        if ($album === true) {
            $this->awalan[] = self::PESAN_ALBUM;
        }

        return ! $this->anggaranGambarDitolak($user, $chatId, $foto);
    }

    /** Proses ulang: keadaan percobaan sebelumnya (interaksi + hasil baca foto), sekali pakai (dihapus saat dibaca). */
    private function siapkanKeadaanProsesUlang(TelegramUpdate $update, bool $foto, int $percobaanKe): void
    {
        $this->keadaanTunda = $percobaanKe > 1 ? $this->ambilKeadaan((int) $update->id) : null;
        ['teks_vision' => $teksVisionKeadaan] = ($this->keadaanTunda ?? []) + ['teks_vision' => null];
        $this->teksVision = $foto ? $teksVisionKeadaan : null;
    }

    /**
     * Saringan masuk sebelum typing/unduh: album lalu foto duplikat, urutan yang sama seperti sebelumnya.
     *
     * @param  array<string, mixed>  $message
     * @return array{0: bool, 1: ?bool} [lanjut diproses, penanda album]
     */
    private function saringMasukChat(TelegramUpdate $update, User $user, array $message, bool $foto, int $percobaan): array
    {
        [$album, $albumDilewati] = $this->saringAlbum($message, $user, $foto, $percobaan);

        if ($albumDilewati) {
            return [false, null];
        }

        [$kunciFoto, $fotoDuplikat] = $this->saringFotoDuplikat($message, $user, $foto, $update);
        $this->kunciFotoAktif = $kunciFoto;

        return [! $fotoDuplikat, $album];
    }

    /** True bila masukan berupa balasan langsung (galat ramah / AiReply) dan sudah dikirim. */
    private function kirimInputLangsung(int $chatId, AiInput|AiReply|string $input): bool
    {
        if (is_string($input)) {
            $this->send($chatId, $input);

            return true;
        }

        if ($input instanceof AiReply) {
            $this->deliver($chatId, $input);

            return true;
        }

        return false;
    }

    /**
     * Album: foto kedua dst. dalam media group yang sama tidak diunduh, tidak dikirim ke LLM, tidak dibalas.
     * Proses ulang foto pertama album tidak dicek lagi (penanda grup sudah dipasang percobaan pertama).
     *
     * @param  array<string, mixed>  $message
     * @return array{0: ?bool, 1: bool} [penanda album, dilewati]
     */
    private function saringAlbum(array $message, User $user, bool $foto, int $percobaanKe): array
    {
        $album = $foto && $percobaanKe === 1 ? $this->kunciAlbum($message, $user) : null;

        if ($album !== false) {
            return [$album, false];
        }

        $this->jenisHasil = 'album_dilewati';
        Log::info('ai.foto_album_dilewati', ['user_id' => $user->getKey()]);

        return [null, true];
    }

    /**
     * Foto yang SAMA (file_unique_id) dikirim ulang saat foto itu masih diproses/menunggu proses ulang: diabaikan
     * tanpa unduh/LLM/balasan (hasil dikirim oleh pemrosesan pertama).
     *
     * @param  array<string, mixed>  $message
     * @return array{0: ?string, 1: bool} [kunci penanda foto, duplikat]
     */
    private function saringFotoDuplikat(array $message, User $user, bool $foto, TelegramUpdate $update): array
    {
        $kunciFoto = $foto ? self::kunciFotoSama($message, $user) : null;

        if ($kunciFoto === null || $this->pegangFoto($kunciFoto, (int) $update->id, 300)) {
            return [$kunciFoto, false];
        }

        $this->jenisHasil = 'foto_duplikat';
        Log::info('ai.foto_duplikat_dilewati', ['user_id' => $user->getKey()]);

        return [null, true];
    }

    /** True bila batas laju AI tercapai untuk media ini; balasan ramah sudah dikirim. */
    private function batasLajuMediaTercapai(User $user, int $chatId, bool $suara, bool $foto): bool
    {
        if (! ($suara || $foto) || ! $this->agent->batasLajuTercapai($user)) {
            return false;
        }

        $this->deliver($chatId, new AiReply('Batas penggunaan Agen AI tercapai. Coba lagi nanti atau isi formulir di Mini App.', fallback: true));

        return true;
    }

    /**
     * Pelindung token global: foto ~AI_IMAGE_TOKENS; sisa kuota menit/hari tidak cukup -> balas SEBELUM unduh.
     * Hasil baca foto dipakai ulang -> tidak ada unduhan maupun panggilan vision lagi.
     */
    private function anggaranGambarDitolak(User $user, int $chatId, bool $foto): bool
    {
        if (! $foto || $this->teksVision !== null || ! $this->agent->acceptsImages()) {
            return false;
        }

        try {
            $this->agent->cekAnggaranGambar();

            return false;
        } catch (LlmException $e) {
            Log::info('ai.foto_ditolak', ['user_id' => $user->getKey(), 'alasan' => $e->category, 'detail' => $e->detail]);
            $this->deliver($chatId, new AiReply($e->friendlyMessage(), fallback: true));

            return true;
        }
    }

    /**
     * Masukan AI dari pesan ini; hasil baca foto proses ulang dipakai tanpa unduh lagi.
     *
     * @param  array<string, mixed>  $message
     */
    private function bangunInputAi(array $message, User $user): AiInput|AiReply|string
    {
        if ($this->teksVision === null) {
            return $this->buildInput($message, (int) $user->getKey());
        }

        ['caption' => $caption] = $message + ['caption' => null];
        $this->fotoSiapDikirim = true;

        return AiInput::photo([], is_string($caption) ? $caption : '');
    }

    /** Jalankan agen untuk masukan yang sah, catat privasi foto, tangani tunda, dan kirim balasan. */
    private function jalankanAgen(TelegramUpdate $update, User $user, int $chatId, AiInput $input, int $percobaan, bool $bolehTunda): ?int
    {
        ['interaksi_id' => $interaksiId] = ($this->keadaanTunda ?? []) + ['interaksi_id' => null];

        // Hanya FOTO yang ditunda (jalur teks/suara tidak berubah: teks memakai retry klien yang sudah ada, suara akan
        // mentranskripsi ulang). Foto memakai opsi tanpa_ulang di klien, jadi retry job tidak bertumpuk dengan retry
        // klien. Foto hanya ditunda bila hasil baca dapat disimpan tanpa menulis berkas (store bukan driver 'file').
        $reply = $this->agent->handle($user, $input, new PercobaanAi(
            ke: max(1, $percobaan),
            bolehTunda: $this->bolehTundaFoto($input, $bolehTunda),
            interaksiId: $interaksiId === null ? null : (int) $interaksiId,
            teksVision: $this->teksVision,
        ));

        // Privasi foto: penanda dipasang HANYA bila gambar benar-benar dikirim ke penyedia (bukan ditolak batas
        // laju / pelindung token / galat sebelum panggilan penyedia).
        if ($this->fotoSiapDikirim && $reply->mediaTerkirim) {
            $this->beriTahuPrivasi((int) $user->getKey());
        }

        $tunda = $this->selesaikanTundaAgen($update, $chatId, $reply);

        if ($tunda !== null) {
            return $tunda;
        }

        $this->deliver($chatId, $reply, $user, $input->type === JenisInputAi::Suara ? $input->text : null);

        return null;
    }

    /** Hanya FOTO yang boleh ditunda, dan hanya bila hasil baca dapat disimpan tanpa menulis berkas. */
    private function bolehTundaFoto(AiInput $input, bool $bolehTunda): bool
    {
        return $bolehTunda && $input->type === JenisInputAi::Foto && self::simpananAman();
    }

    /** Jeda tunda bila balasan agen meminta ditunda (penanda foto diperpanjang), atau null bila selesai. */
    private function selesaikanTundaAgen(TelegramUpdate $update, int $chatId, AiReply $reply): ?int
    {
        if ($reply->tunda === null) {
            return null;
        }

        $this->tundaHasil = $this->tunda($update, $chatId, $reply->tunda);

        if ($this->kunciFotoAktif !== null) {
            $this->pegangFoto($this->kunciFotoAktif, (int) $update->id, $this->tundaHasil + 600);
        }

        return $this->tundaHasil;
    }

    /**
     * Penanda foto sedang diproses per pengguna + file_unique_id (di-hash; tanpa isi). Null = tanpa file_unique_id.
     *
     * @param  array<string, mixed>  $message
     */
    private static function kunciFotoSama(array $message, User $user): ?string
    {
        ['photo' => $photo] = $message + ['photo' => null];
        $ukuran = array_values(array_filter((array) $photo, 'is_array'));
        ['file_unique_id' => $unik] = ($ukuran === [] ? [] : end($ukuran)) + ['file_unique_id' => null];

        return is_string($unik) && $unik !== '' ? 'ai:foto:proses:'.$user->getKey().':'.hash('sha256', $unik) : null;
    }

    /**
     * True bila penanda foto dipegang update ini (baru dipasang, atau sudah milik update ini); TTL diperbarui. Kunci
     * penanda dicatat per update (ai:foto:kunci:{id}) agar bersihkan() dapat melepasnya dari jalur mana pun (job).
     */
    private function pegangFoto(string $kunci, int $updateId, int $ttl): bool
    {
        if (! Cache::add($kunci, $updateId, $ttl)) {
            if ((int) Cache::get($kunci) !== $updateId) {
                return false;
            }

            Cache::put($kunci, $updateId, $ttl);
        }

        Cache::put(self::kunciPenandaFoto($updateId), $kunci, $ttl);

        return true;
    }

    private static function kunciPenandaFoto(int $updateId): string
    {
        return 'ai:foto:kunci:'.$updateId;
    }

    /** True bila ada keadaan tunda (release 429) untuk update ini; dipakai job sebelum memproses percobaan ke-2 dst. */
    public static function adaKeadaan(int $updateId): bool
    {
        return self::simpanan()->has(self::kunciKeadaan($updateId));
    }

    /**
     * Hapus keadaan proses ulang (hasil baca foto terenkripsi), penanda pemberitahuan, dan penanda foto yang dipegang
     * update ini. Dipanggil di SEMUA jalur keluar (handler selesai, job ditolak/tanpa sesi/dilewati, failed()).
     */
    public static function bersihkan(int $updateId): void
    {
        self::simpanan()->forget(self::kunciKeadaan($updateId));
        Cache::forget('ai:tunda:info:'.$updateId);
        $kunci = Cache::pull(self::kunciPenandaFoto($updateId));

        if (is_string($kunci) && (int) Cache::get($kunci) === $updateId) {
            Cache::forget($kunci);
        }
    }

    /** Store cache untuk keadaan proses ulang (config ai.retry_429.cache_store; null = store bawaan). */
    private static function simpanan(): Repository
    {
        $store = config('ai.retry_429.cache_store');

        return Cache::store(is_string($store) && $store !== '' ? $store : null);
    }

    /** Hasil baca foto hanya boleh disimpan di store yang TIDAK menulis berkas (driver 'file' ditolak). */
    private static function simpananAman(): bool
    {
        $store = config('ai.retry_429.cache_store');
        $nama = is_string($store) && $store !== '' ? $store : (string) config('cache.default');

        return (string) config("cache.stores.{$nama}.driver") !== 'file';
    }

    /** Pemberitahuan sekali saat pesan ditunda (429 token per menit) agar pengguna tidak mengirim ulang. */
    public const PESAN_TUNDA_FOTO = 'Foto diterima, sedang diproses. Layanan AI sedang penuh; hasilnya dikirim otomatis sekitar 1 menit lagi. Tidak perlu mengirim ulang.';

    /**
     * Simpan keadaan untuk proses ulang (terenkripsi, TTL = jeda + 10 menit; hasil baca foto = DATA pengguna, tidak
     * pernah di-log) lalu kirim TEPAT SATU pemberitahuan per update (penanda Cache::add). Mengembalikan jeda release.
     */
    private function tunda(TelegramUpdate $update, int $chatId, TundaAi $tunda): int
    {
        $ttl = $tunda->detik + 600;
        $this->simpanKeadaanTunda($update, $tunda, $ttl);
        $this->catatTunda($tunda);

        if (Cache::add('ai:tunda:info:'.$update->id, 1, $ttl)) {
            $this->send($chatId, self::PESAN_TUNDA_FOTO);
        }

        return $tunda->detik;
    }

    /** Simpan keadaan proses ulang terenkripsi (hasil baca foto = DATA pengguna, tidak pernah di-log). */
    private function simpanKeadaanTunda(TelegramUpdate $update, TundaAi $tunda, int $ttl): void
    {
        self::simpanan()->put(self::kunciKeadaan((int) $update->id), Crypt::encryptString((string) json_encode([
            'interaksi_id' => $tunda->interaksiId,
            'teks_vision' => $tunda->teksVision,
        ], JSON_UNESCAPED_UNICODE)), $ttl);
    }

    /** Log tunda hanya angka/kode: interaksi, jeda, dan ada/tidaknya hasil baca foto. */
    private function catatTunda(TundaAi $tunda): void
    {
        Log::info('ai.pesan_ditunda', ['interaksi_id' => $tunda->interaksiId, 'jeda' => $tunda->detik, 'vision_disimpan' => $tunda->teksVision !== null]);
    }

    /** @return array{interaksi_id?: int|null, teks_vision?: string|null}|null */
    private function ambilKeadaan(int $updateId): ?array
    {
        $isi = self::simpanan()->pull(self::kunciKeadaan($updateId));

        if (! is_string($isi)) {
            return null;
        }

        try {
            $data = json_decode(Crypt::decryptString($isi), true);
        } catch (Throwable) {
            return null;
        }

        if (! is_array($data)) {
            return null;
        }

        ['interaksi_id' => $interaksiId, 'teks_vision' => $teksVision] = $data + ['interaksi_id' => null, 'teks_vision' => null];

        return [
            'interaksi_id' => is_int($interaksiId) ? $interaksiId : null,
            'teks_vision' => is_string($teksVision) && $teksVision !== '' ? $teksVision : null,
        ];
    }

    private static function kunciKeadaan(int $updateId): string
    {
        return 'ai:tunda:'.$updateId;
    }
}
