<?php

namespace App\Services\Telegram\Bot;

use App\Models\BotAksi;
use App\Models\User;
use App\Services\Auth\MasukWebService;
use App\Services\Auth\SesiService;
use App\Services\Telegram\Bot\Layar\KonteksLayar;
use App\Services\Telegram\TelegramApiException;
use App\Services\Telegram\TelegramBotService;
use App\Services\Telegram\TelegramUpdateHandler;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Router callback_query & balasan catatan Bot (R-02).
 *
 * Urutan verifikasi tiap callback (WAJIB, jangan diubah):
 *   1. rate limit per telegram_id;
 *   (percabangan: prefiks `n1` = navigasi baca dapat dipakai ulang -> navigasiBaca(), urutan langkah sama;
 *    selain itu jalur aksi `b1` sekali pakai di bawah);
 *   2. MAC callback_data + muat baris + status/kedaluwarsa + ikatan from.id/chat.id/user_id;
 *   3. muat ulang pengguna dari basis data (aktif);
 *   4. SesiService::punyaSesiPenuh (tanpa sesi: petunjuk login, bukan data, token tidak dihabiskan);
 *   5. hak dihitung ulang (Rbac::canDecide + pivot + SPPG record + Policy) -> BotKeputusanService::periksa;
 *      aksi tulis (PR-3: kirim ulang rekap, mulai perjalanan, tindak lanjut keluhan) -> BotAksiTulisService::periksa
 *      (peran + RBAC + SPPG + Policy + versi yang dilihat);
 *      konfirmasi draf Agen AI (Lanjutkan / Ya, yakin / Batal) -> token dikonsumsi atomik lalu BotAksiAiService ->
 *      AiDraftExecutor (pengguna dimuat ulang, sesi penuh, Rbac/Policy/Form Request lewat sub-request REST);
 *   6. konsumsi token atomik, lalu panggil service bisnis.
 * Isi callback_data tidak pernah menjadi sumber hak akses.
 *
 * Jalur `n1` (R-02 v2): 2. MAC + kedaluwarsa + ikatan telegram_id (chat.id == from.id); 3. muat ulang pengguna;
 * 4. sesi penuh; 5-6. BotNavigasi::buka (RBAC peran saat ini, SPPG/pivot, Policy, render). Tanpa baris DB.
 */
class BotCallbackHandler
{
    use MenampilkanLayarBot, MenanganiBukanSayaBot, MenanganiCatatanBot;

    public const TIDAK_BERLAKU = 'Tombol sudah tidak berlaku. Ketik /menu.';

    public const TIDAK_BERHAK = 'Anda tidak berhak melakukan aksi ini.';

    public const TIDAK_BERHAK_LIHAT = 'Anda tidak berhak membuka layar ini.';

    public const PILIH_SPPG = 'Pilih SPPG terlebih dahulu lewat /menu.';

    public const SUDAH_TERBARU = 'Sudah yang terbaru.';

    public const MENU_DIPERBARUI = 'Menu diperbarui.';

    /** Teks netral pengganti layar data lama saat klik ditolak (tanpa data, tanpa tombol). */
    public const LAYAR_DITUTUP_SESI = 'Sesi Anda berakhir. Masuk lewat Mini App untuk melanjutkan.';

    public const LAYAR_DITUTUP_HAK = 'Layar ini tidak lagi tersedia untuk akun Anda. Ketik /menu.';

    public const PERLU_MASUK_SINGKAT = 'Masuk lewat Mini App terlebih dahulu.';

    private const TAMPIL_EDIT = 'edit';

    private const TAMPIL_TIDAK_BERUBAH = 'tidak_berubah';

    private const TAMPIL_KIRIM = 'kirim';

    public function __construct(
        private readonly TelegramBotService $bot,
        private readonly BotAksiService $aksi,
        private readonly SesiService $sesi,
        private readonly BotKeputusanService $keputusan,
        private readonly BotNavigasi $nav,
        private readonly BotAksiTulisService $tulis,
        private readonly BotAksiAiService $ai,
        private readonly MasukWebService $masukWeb,
    ) {}

    private function izinkanFrekuensi(KonteksCallback $konteks): bool
    {
        if (RateLimiter::tooManyAttempts('tg:cbgagal:'.$konteks->fromId, (int) config('telegram.callback_gagal_rate', 10))) {
            $this->jawab($konteks->id);

            return false;
        }

        if (! RateLimiter::attempt('tg:cb:'.$konteks->fromId, (int) config('telegram.callback_rate', 30), fn () => true, 60)) {
            $this->jawab($konteks->id, 'Terlalu cepat. Coba lagi sebentar.');

            return false;
        }

        return true;
    }

    /** @param array<string, mixed> $query objek CallbackQuery Telegram */
    public function handle(array $query): void
    {
        $konteks = KonteksCallback::dariQuery($query);

        // Bukan callback dari manusia di chat pribadi: hanya hentikan indikator tunggu, tanpa memproses.
        if ($konteks === null) {
            ['id' => $idCallback] = $query + ['id' => null];
            $this->jawab(is_string($idCallback) ? $idCallback : null);

            return;
        }

        if (! $this->izinkanFrekuensi($konteks)) {
            return;
        }

        $this->arahkanCallback($konteks);
    }

    private function arahkanCallback(KonteksCallback $konteks): void
    {
        // Tombol "Bukan saya" pada pesan kode MASUK WEB (R04-2, `w1`): tidak memerlukan sesi penuh (hanya membatalkan
        // tantangan login web milik akun Telegram pengirim; MAC mengikat ke from.id). Tidak mengunci akun.
        if (MasukWebService::cocokPrefiksBukanSaya($konteks->data)) {
            $this->bukanSayaWeb($konteks);

            return;
        }

        // Tombol "Bukan saya" pada notifikasi login web sukses (R04-4, `w2`): token sekali pakai milik akun Telegram
        // pengirim (MAC ke from.id); mencabut semua sesi web + browser tepercaya. Tidak memerlukan sesi penuh.
        if (MasukWebService::cocokPrefiksBukanSayaLogin($konteks->data)) {
            $this->bukanSayaLogin($konteks);

            return;
        }

        // Percabangan token: n1 = navigasi baca (dapat dipakai ulang, tanpa baris DB); selain itu b1.
        if (BotNavCodec::cocokPrefiks($konteks->data)) {
            $this->navigasiBaca($konteks);

            return;
        }

        $this->prosesAksi($konteks);
    }

    private function prosesAksi(KonteksCallback $konteks): void
    {
        // 2-3. MAC + baris + ikatan + pengguna dimuat ulang. Semua kegagalan dijawab seragam (tanpa oracle).
        $user = $this->cariUser($konteks->fromId);
        $aksi = $this->aksi->temukan($konteks->data, $konteks->fromId);

        if ($aksi === null || $user === null || ! $user->canAuthenticate() || ! $this->aksi->berlaku($aksi, $konteks->fromId, $konteks->chatId, $user)) {
            RateLimiter::hit('tg:cbgagal:'.$konteks->fromId, 60);
            $this->jawab($konteks->id, self::TIDAK_BERLAKU);

            return;
        }

        $konteks = $konteks->denganPenggunaAksi($user, $aksi);

        // 4. Sesi login penuh.
        if ($this->tanganiTanpaSesiCallback($konteks)) {
            return;
        }

        // Konfirmasi draf Agen AI (semua peran; hak dihitung ulang AiDraftExecutor).
        if (BotAksiAiService::milik($aksi->jenis)) {
            $this->aksiAi($konteks);

            return;
        }

        // 5-7 aksi tulis berkonfirmasi (kirim ulang rekap, mulai perjalanan, tindak lanjut keluhan).
        if (BotAksiTulisService::milik($aksi->jenis)) {
            $this->aksiTulis($konteks);

            return;
        }

        $this->putuskanAksiKeputusan($konteks);
    }

    /** True bila sesi penuh tidak ada dan callback sudah ditangani (token tidak dihabiskan, draf tidak dijalankan). */
    private function tanganiTanpaSesiCallback(KonteksCallback $konteks): bool
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();

        if ($this->sesi->punyaSesiPenuh($user)) {
            return false;
        }

        $this->aksi->batalkanCatatan($konteks->fromId);
        $this->jawab($konteks->id, self::PERLU_MASUK_SINGKAT);

        // Aksi tulis (R-02 PR-3) & draf Agen AI: layar asal dinetralkan seperti pola n1.
        if (BotAksiTulisService::milik($aksi->jenis) || BotAksiAiService::milik($aksi->jenis)) {
            $this->netralkan($konteks->chatId, $konteks->messageId, self::LAYAR_DITUTUP_SESI);
        }

        $this->kirim($konteks->chatId, new BotLayar(TelegramUpdateHandler::PERLU_MASUK, $this->bukaAplikasi(), false));
        $this->catat($aksi, $user, 'tanpa_sesi');

        return true;
    }

    /** Langkah 5-6 aksi keputusan: hak dihitung ulang, token dikonsumsi atomik, lalu aksi dijalankan. */
    private function putuskanAksiKeputusan(KonteksCallback $konteks): void
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();

        // 5. Hak dihitung ulang.
        $tolak = $this->keputusan->periksa($user, $aksi);

        if ($tolak !== null) {
            $this->jawab($konteks->id, $tolak === BotKeputusanService::TIDAK_ADA ? 'Data tidak ditemukan atau sudah tidak berlaku.' : self::TIDAK_BERHAK, alert: true);
            $this->catat($aksi, $user, $tolak);

            return;
        }

        // 6. Konsumsi atomik, lalu aksi.
        $ke = $aksi->jenis === BotAksi::JENIS_TOLAK ? BotAksi::STATUS_MENUNGGU_CATATAN : BotAksi::STATUS_DIPAKAI;

        if (! $this->aksi->konsumsi($aksi, $ke)) {
            RateLimiter::hit('tg:cbgagal:'.$konteks->fromId, 60);
            $this->jawab($konteks->id, self::TIDAK_BERLAKU);

            return;
        }

        $this->jawab($konteks->id);
        $this->eksekusiKeputusan($konteks);
    }

    /** Jalankan aksi keputusan yang tokennya sudah dikonsumsi; galat dicatat tanpa membocorkan isi. */
    private function eksekusiKeputusan(KonteksCallback $konteks): void
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();

        try {
            match ($aksi->jenis) {
                BotAksi::JENIS_DAFTAR => $this->navigasi($aksi, $konteks->chatId, $konteks->messageId, $this->keputusan->mulai($user, $konteks->chatId, $aksi->sppg_id === null ? null : (int) $aksi->sppg_id)),
                BotAksi::JENIS_PILIH_SPPG => $this->navigasi($aksi, $konteks->chatId, $konteks->messageId, $this->keputusan->daftar($user, $konteks->chatId, (int) $aksi->sppg_id)),
                BotAksi::JENIS_TINJAU => $this->navigasi($aksi, $konteks->chatId, $konteks->messageId, $this->keputusan->tinjau($user, $konteks->chatId, $aksi)),
                BotAksi::JENIS_SETUJU => $this->setujui($user, $aksi, $konteks->chatId, $konteks->messageId),
                BotAksi::JENIS_TOLAK => $this->mintaCatatan($user, $aksi, $konteks->chatId, $konteks->messageId),
                default => null,
            };
        } catch (\Throwable $e) {
            BotGalat::catat($e, 'callback');
            $this->aksi->selesai($aksi, 'gagal');
            $this->kirim($konteks->chatId, new BotLayar('Terjadi kesalahan. Ketik /menu untuk memulai lagi.', null, false));
            $this->catat($aksi, $user, 'gagal');
        }
    }

    /**
     * Klik tombol navigasi `n1`. Callback dijawab TEPAT SEKALI di akhir (finally), setelah layar diedit, sehingga
     * edit tanpa perubahan dapat dijawab "Sudah yang terbaru". Kegagalan token/pengguna dijawab seragam.
     */
    private function navigasiBaca(KonteksCallback $konteks): void
    {
        $jawaban = null;
        $alert = false;

        try {
            // 2. MAC + kedaluwarsa + ikatan telegram_id; chat pribadi milik pengirim sendiri. 3. Pengguna dimuat ulang.
            $tujuanPengguna = $this->tujuanDanPenggunaNavigasi($konteks);

            if ($tujuanPengguna === null) {
                $jawaban = self::TIDAK_BERLAKU;

                return;
            }

            [$tujuan, $user] = $tujuanPengguna;

            // 4. Sesi login penuh: hanya tombol masuk, tanpa data; jendela catatan ditutup.
            $jawabanTanpaSesi = $this->tanganiTanpaSesiNavigasi($konteks, $user, $tujuan);

            if ($jawabanTanpaSesi !== null) {
                $jawaban = $jawabanTanpaSesi;

                return;
            }

            [$jawaban, $alert] = $this->bukaHasilNavigasi($konteks, $user, $tujuan);
        } catch (\Throwable $e) {
            BotGalat::catat($e, 'navigasi');
            $jawaban = 'Terjadi kesalahan. Ketik /menu untuk memulai lagi.';
        } finally {
            $this->jawab($konteks->id, $jawaban, $alert);
        }
    }

    /**
     * Tujuan navigasi dan pengguna aktif pemiliknya, atau null bila token/ikatan/pengguna tidak sah
     * (kegagalan dicatat ke rate limit callback gagal, dijawab seragam oleh pemanggil).
     *
     * @return array{0: BotNavTujuan, 1: User}|null
     */
    private function tujuanDanPenggunaNavigasi(KonteksCallback $konteks): ?array
    {
        $fromId = $konteks->fromId;
        $tujuan = BotNavCodec::urai($konteks->data, $fromId);
        $user = $tujuan === null || $konteks->chatId !== $fromId ? null : $this->cariUser($fromId);

        if ($tujuan === null || $user === null || ! $user->canAuthenticate()) {
            RateLimiter::hit('tg:cbgagal:'.$fromId, 60);

            return null;
        }

        return [$tujuan, $user];
    }

    /**
     * Buka layar tujuan navigasi dan tentukan jawaban callback-nya. Kedaluwarsa bukan galat:
     * beranda segar dirender di tempat (hak tetap dicek ulang).
     *
     * @return array{0: ?string, 1: bool} [jawaban, alert]
     */
    private function bukaHasilNavigasi(KonteksCallback $konteks, User $user, BotNavTujuan $tujuan): array
    {
        $kedaluwarsa = $tujuan->kedaluwarsa;
        $layar = $kedaluwarsa ? BotLayarRegistry::BERANDA : $tujuan->layar;
        $sppgId = $kedaluwarsa ? null : $tujuan->sppgId;
        $hasil = $this->nav->buka($user, $layar, $sppgId, $this->konteksLayarNavigasi($konteks, $kedaluwarsa));

        return $this->tanganiHasilNavigasi($konteks, $hasil);
    }

    /** Konteks render layar navigasi; tujuan kedaluwarsa membawa catatan menu diperbarui. */
    private function konteksLayarNavigasi(KonteksCallback $konteks, bool $kedaluwarsa): KonteksLayar
    {
        return new KonteksLayar($konteks->chatId, $konteks->fromId, $kedaluwarsa ? self::MENU_DIPERBARUI : null);
    }

    /** Jawaban callback bila sesi penuh tidak ada (layar dinetralkan, petunjuk masuk dikirim), atau null. */
    private function tanganiTanpaSesiNavigasi(KonteksCallback $konteks, User $user, BotNavTujuan $tujuan): ?string
    {
        if ($this->sesi->punyaSesiPenuh($user)) {
            return null;
        }

        $this->aksi->batalkanCatatan($konteks->fromId);
        $this->netralkan($konteks->chatId, $konteks->messageId, self::LAYAR_DITUTUP_SESI);
        $this->kirim($konteks->chatId, new BotLayar(TelegramUpdateHandler::PERLU_MASUK, $this->bukaAplikasi(), false));
        Log::info('bot.nav', ['layar' => $tujuan->layar, 'hasil' => 'tanpa_sesi', 'user_id' => (int) $user->getKey()]);

        return self::PERLU_MASUK_SINGKAT;
    }

    /**
     * Tampilkan hasil navigasi baca dan tentukan jawaban callback-nya.
     *
     * @return array{0: ?string, 1: bool} [jawaban, alert]
     */
    private function tanganiHasilNavigasi(KonteksCallback $konteks, BotNavHasil $hasil): array
    {
        return match ($hasil->status) {
            BotNavHasil::OK => [$this->jawabanNavigasiOk($konteks, $hasil), false],
            BotNavHasil::TIDAK_BERHAK => $this->tolakNavigasi($konteks),
            BotNavHasil::PILIH_SPPG => [self::PILIH_SPPG, true],
            BotNavHasil::TERLALU_CEPAT => ['Terlalu cepat. Coba lagi sebentar.', false],
            default => $this->gagalNavigasi($konteks),
        };
    }

    /** Tampilkan layar navigasi; jawaban "Sudah yang terbaru" bila edit tidak mengubah isi. */
    private function jawabanNavigasiOk(KonteksCallback $konteks, BotNavHasil $hasil): ?string
    {
        $layar = $hasil->layar;

        return $layar !== null && $this->tampilkan($konteks->chatId, $konteks->messageId, $layar) === self::TAMPIL_TIDAK_BERUBAH
            ? self::SUDAH_TERBARU
            : null;
    }

    /** @return array{0: string, 1: bool} */
    private function tolakNavigasi(KonteksCallback $konteks): array
    {
        $this->netralkan($konteks->chatId, $konteks->messageId, self::LAYAR_DITUTUP_HAK);

        return [self::TIDAK_BERHAK_LIHAT, true];
    }

    /** @return array{0: string, 1: bool} */
    private function gagalNavigasi(KonteksCallback $konteks): array
    {
        RateLimiter::hit('tg:cbgagal:'.$konteks->fromId, 60);

        return [self::TIDAK_BERLAKU, false];
    }

    public const BUKAN_SAYA_DIBATALKAN = 'Permintaan MASUK WEB dibatalkan. Kode di pesan ini tidak berlaku lagi dan semua sesi web akun Anda telah dikeluarkan. Karena sandi Anda dipakai orang lain, segera ganti password lewat Mini App SiGAP dan hubungi Admin.';

    /** R04-4 (#88): kode sudah dipakai (w1) atau notifikasi login sukses (w2) -> semua akses web dicabut. */
    public const BUKAN_SAYA_SESI_DICABUT = 'Semua sesi web akun Anda telah dikeluarkan dan browser tepercaya dicabut. Sesi Mini App Anda tetap. Sandi Anda kemungkinan diketahui orang lain: SEGERA ganti password lewat Mini App SiGAP (tombol di bawah) dan hubungi Admin.';

    public const BUKAN_SAYA_SUDAH_DIPAKAI = 'Kode ini SUDAH dipakai untuk masuk web. Bila itu bukan Anda, segera ubah password lewat Mini App SiGAP (semua sesi ikut keluar) dan hubungi Admin.';

    public const BUKAN_SAYA_TIDAK_BERLAKU = 'Permintaan MASUK WEB ini sudah tidak berlaku. Bila Anda tidak mencoba masuk, ubah password lewat Mini App SiGAP dan hubungi Admin.';

    /**
     * Langkah 5-7 untuk token aksi tulis. Dipanggil SETELAH langkah 1-4 (rate limit, MAC + baris + ikatan, pengguna
     * dimuat ulang, sesi penuh). Hak + SPPG + Policy + versi dihitung ulang (BotAksiTulisService::periksa); ditolak hak
     * -> token tidak dihabiskan dan layar asal dinetralkan; keadaan berubah -> token basi ditutup + "data sudah berubah";
     * lalu konsumsi atomik (grup Ya/Batal: hanya satu yang pernah lolos), baru satu pemanggilan service.
     */
    private function aksiTulis(KonteksCallback $konteks): void
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();

        if ($this->tanganiPenolakanAksiTulis($konteks, $this->tulis->periksa($user, $aksi))) {
            return;
        }

        if (! $this->aksi->konsumsi($aksi)) {
            RateLimiter::hit('tg:cbgagal:'.$konteks->fromId, 60);
            $this->jawab($konteks->id, self::TIDAK_BERLAKU);

            return;
        }

        $this->eksekusiAksiTulis($konteks);
    }

    /** Jalankan aksi tulis yang tokennya sudah dikonsumsi, tampilkan hasilnya, dan catat. */
    private function eksekusiAksiTulis(KonteksCallback $konteks): void
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();
        $dijawab = false;
        $hasil = null;

        try {
            ['hasil' => $hasil, 'layar' => $layar] = $this->jalankanAksiTulis($konteks);
            $this->aksi->selesai($aksi, $hasil);
            $this->jawab($konteks->id, $hasil === 'batal' ? 'Dibatalkan.' : null);
            $dijawab = true;
            $this->tampilkan($konteks->chatId, $konteks->messageId, $layar);
            $this->catat($aksi, $user, $hasil);
        } catch (\Throwable $e) {
            BotGalat::catat($e, 'aksi_tulis');
            $this->selesaikanGalatAksiTulis($konteks, $hasil, $dijawab);
        }
    }

    /** True bila pemeriksaan aksi tulis menolak (keadaan berubah / hak) dan callback sudah ditangani. */
    private function tanganiPenolakanAksiTulis(KonteksCallback $konteks, ?string $tolak): bool
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();

        if (in_array($tolak, [BotAksiTulisService::BERUBAH, BotAksiTulisService::DI_LUAR_JENDELA, BotAksiTulisService::SEDANG_DIKIRIM], true)) {
            if ($this->aksi->konsumsi($aksi)) {
                $this->aksi->selesai($aksi, $tolak === BotAksiTulisService::BERUBAH ? 'konflik_versi' : $tolak);
            }

            $this->jawab($konteks->id, $tolak === BotAksiTulisService::BERUBAH ? 'Data sudah berubah.' : 'Aksi tidak lagi tersedia.', alert: true);
            $this->tampilkan($konteks->chatId, $konteks->messageId, $this->tulis->layarTolakKeadaan($user, $aksi, $konteks->chatId, $tolak));
            $this->catat($aksi, $user, $tolak);

            return true;
        }

        if ($tolak !== null) {
            // Ditolak hak/data hilang: token dan saudara satu layar (Ya/Batal) ikut kedaluwarsa (bukan dipakai); tanpa efek.
            $this->aksi->kedaluwarsakan($aksi);
            $this->jawab($konteks->id, $tolak === BotAksiTulisService::TIDAK_ADA ? 'Data tidak ditemukan atau sudah tidak berlaku.' : self::TIDAK_BERHAK, alert: true);
            $this->netralkan($konteks->chatId, $konteks->messageId, self::LAYAR_DITUTUP_HAK);
            $this->catat($aksi, $user, $tolak);

            return true;
        }

        return false;
    }

    /**
     * Satu pemanggilan service aksi tulis sesuai tahap token (konfirmasi / batal / jalankan).
     *
     * @return array{hasil: string, layar: BotLayar}
     */
    private function jalankanAksiTulis(KonteksCallback $konteks): array
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();
        $chatId = $konteks->chatId;

        if (BotAksiTulisService::tahapAksi($aksi)) {
            return ['hasil' => 'konfirmasi', 'layar' => $this->tulis->konfirmasi($user, $aksi, $chatId)];
        }

        if ($aksi->jenis === BotAksi::JENIS_BATAL_AKSI) {
            return ['hasil' => 'batal', 'layar' => $this->tulis->layarBatal($user, $aksi, $chatId)];
        }

        return $this->tulis->jalankan($user, $aksi, $chatId);
    }

    /** Selesaikan aksi tulis yang gagal di tengah jalan tanpa menyuruh mencoba lagi secara buta. */
    private function selesaikanGalatAksiTulis(KonteksCallback $konteks, ?string $hasil, bool $dijawab): void
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();

        // Efek bisnis sudah terjadi (mis. galat saat menampilkan hasil setelah commit): catat hasil sebenarnya dan
        // jangan menyuruh mencoba lagi secara buta (kirim rekap/notifikasi perjalanan tidak dapat ditarik).
        $berefek = in_array($hasil, BotAksiTulisService::HASIL_BEREFEK, true);
        $this->aksi->selesai($aksi, $berefek ? $hasil : 'gagal');

        if (! $dijawab) {
            $this->jawab($konteks->id);
        }

        $this->kirim($konteks->chatId, new BotLayar($berefek ? BotAksiTulisService::PESAN_SUDAH_DIPROSES : 'Terjadi kesalahan. Ketik /menu untuk memulai lagi.', null, false));
        $this->catat($aksi, $user, $berefek ? $hasil : 'gagal');
    }

    // ------------------------------------------------------------------ konfirmasi draf Agen AI

    /**
     * Tombol konfirmasi draf Agen AI. Dipanggil SETELAH langkah 1-4. Hanya chat pribadi pemilik (chat.id == from.id),
     * subjek ai_draft. Token dikonsumsi ATOMIK lebih dulu (Lanjutkan & Batal satu grup: hanya satu yang pernah lolos;
     * klik ganda/replay -> TIDAK_BERLAKU), baru satu langkah AiDraftExecutor. Rahasia hasil (tautan undangan) dikirim
     * sebagai pesan BARU terlindungi (protect_content), tidak di-log.
     */
    private function aksiAi(KonteksCallback $konteks): void
    {
        $aksi = $konteks->aksiToken();

        if ($konteks->chatId !== $konteks->fromId || $aksi->subjek_tipe !== BotAksi::SUBJEK_AI_DRAFT || $aksi->subjek_id === null) {
            RateLimiter::hit('tg:cbgagal:'.$konteks->fromId, 60);
            $this->jawab($konteks->id, self::TIDAK_BERLAKU);

            return;
        }

        if (! $this->aksi->konsumsi($aksi)) {
            RateLimiter::hit('tg:cbgagal:'.$konteks->fromId, 60);
            $this->jawab($konteks->id, self::TIDAK_BERLAKU);

            return;
        }

        $this->eksekusiAi($konteks);
    }

    /** Satu langkah AiDraftExecutor untuk token yang sudah dikonsumsi, termasuk pengiriman rahasia hasil. */
    private function eksekusiAi(KonteksCallback $konteks): void
    {
        $user = $konteks->pengguna();
        $aksi = $konteks->aksiToken();

        $dijawab = false;

        try {
            ['hasil' => $hasil, 'layar' => $layar, 'rahasia' => $rahasia] = $this->ai->tangani($user, $aksi, $konteks->chatId);

            // Rahasia (tautan undangan) dikirim LEBIH DULU. Gagal kirim -> hasil rahasia dicabut otomatis (tautan tidak
            // pernah dapat ditampilkan ulang karena tidak disimpan) dan layar tidak mengklaim tautan sudah dikirim.
            if ($rahasia !== null && ! $this->kirimRahasia($konteks->chatId, $rahasia)) {
                ['hasil' => $hasil, 'layar' => $layar] = $this->ai->rahasiaGagalTerkirim($user, $aksi);
            }

            $this->aksi->selesai($aksi, $hasil);
            $this->jawabHasilAi($konteks, $hasil);
            $dijawab = true;
            $this->tampilkan($konteks->chatId, $konteks->messageId, $layar);
            $this->catat($aksi, $user, $hasil);
        } catch (\Throwable $e) {
            BotGalat::catat($e, 'aksi_ai');
            $this->aksi->selesai($aksi, 'gagal');

            if (! $dijawab) {
                $this->jawab($konteks->id);
            }

            $this->kirim($konteks->chatId, new BotLayar('Terjadi kesalahan. Periksa hasilnya di Mini App sebelum mencoba lagi.', null, false));
            $this->catat($aksi, $user, 'gagal');
        }
    }

    /** Jawab callback konfirmasi draf AI sesuai hasil eksekusi. */
    private function jawabHasilAi(KonteksCallback $konteks, string $hasil): void
    {
        $this->jawab($konteks->id, match ($hasil) {
            'batal' => 'Dibatalkan.',
            'sukses' => 'Berhasil.',
            'dipilih' => 'Dipilih.',
            'ditolak' => self::TIDAK_BERHAK,
            default => null,
        });
    }

    // ------------------------------------------------------------------ aksi

    private function navigasi(BotAksi $aksi, int $chatId, ?int $messageId, BotLayar $layar): void
    {
        $this->tampilkan($chatId, $messageId, $layar);
        $this->aksi->selesai($aksi, 'ok');
    }

    private function setujui(User $user, BotAksi $aksi, int $chatId, ?int $messageId): void
    {
        ['hasil' => $hasil, 'layar' => $layar] = $this->keputusan->putuskan($user, $aksi, 'disetujui', null, $chatId);
        $this->aksi->selesai($aksi, $hasil);
        $this->tampilkan($chatId, $messageId, $layar);
        $this->catat($aksi, $user, $hasil);
    }

    private function mintaCatatan(User $user, BotAksi $aksi, int $chatId, ?int $messageId): void
    {
        [$min, $maks] = BotKeputusanService::batasCatatan($aksi->subjek_tipe);
        $this->hapusTombolTinjau($chatId, $messageId);

        try {
            $terkirim = $this->bot->sendMessage($chatId, "Ketik alasan penolakan ({$min}-{$maks} karakter) sebagai BALASAN pesan ini, atau ketik /batal.", [
                'reply_markup' => TelegramBotService::forceReply('Alasan penolakan'),
            ]);
        } catch (TelegramApiException $e) {
            Log::warning('bot.prompt_catatan_gagal', ['kode' => $e->errorCode]);
            $this->aksi->batalkanCatatan((int) $aksi->telegram_id);

            return;
        }

        ['message_id' => $promptId] = $terkirim + ['message_id' => null];

        if (! is_int($promptId)) {
            $this->aksi->batalkanCatatan((int) $aksi->telegram_id);

            return;
        }

        $this->aksi->simpanPrompt($aksi, $promptId);
        $this->catat($aksi, $user, 'minta_catatan');
    }

    /** Hapus tombol pada layar tinjau; keputusan menunggu alasan. */
    private function hapusTombolTinjau(int $chatId, ?int $messageId): void
    {
        if ($messageId === null) {
            return;
        }

        try {
            $this->bot->editMessageReplyMarkup($chatId, $messageId, null);
        } catch (TelegramApiException $e) {
            Log::warning('bot.hapus_tombol_gagal', ['kode' => $e->errorCode]);
        }
    }

    // ------------------------------------------------------------------ util

    private function cariUser(int $telegramId): ?User
    {
        return User::query()->withoutGlobalScopes()->where('telegram_id', $telegramId)->first();
    }

    /** Log aman: jenis, hasil, user_id, subjek, chat id ter-hash. TANPA catatan, nama, atau data pribadi. */
    private function catat(BotAksi $aksi, User $user, string $hasil): void
    {
        Log::info('bot.aksi', [
            'jenis' => $aksi->jenis,
            'hasil' => $hasil,
            'user_id' => (int) $user->getKey(),
            'subjek' => $this->subjekCatatan($aksi),
            'sppg_id' => $aksi->sppg_id,
            'chat' => $this->hashChatCatatan($aksi),
        ]);
    }

    private function subjekCatatan(BotAksi $aksi): ?string
    {
        return $aksi->subjek_tipe === null ? null : $aksi->subjek_tipe.':'.$aksi->subjek_id;
    }

    private function hashChatCatatan(BotAksi $aksi): string
    {
        return substr(hash_hmac('sha256', 'chat|'.$aksi->chat_id, (string) config('app.key')), 0, 16);
    }
}
