<?php

namespace App\Services\Ai;

use App\Enums\HasilAi;
use App\Models\User;
use App\Services\Ai\Llm\LlmClient;
use App\Services\Ai\Llm\LlmException;
use App\Services\Ai\Llm\SupportsVision;
use Illuminate\Support\Facades\RateLimiter;
use Throwable;

/**
 * Orkestrator Agen AI (FR-11), fasad satu pesan: pengguna aktif dan batas laju, interaksi
 * dicatat, masukan dibersihkan, lalu loop tool-calling dijalankan kolaboratornya.
 *
 * Pembagian kerja per pesan (keadaan bersama di KonteksPesanAi):
 * PersiapanPesanAi membaca foto, menyaring dan memilih tool per peran, dan menyusun prompt;
 * LoopAgentAi menjalankan iterasi model dan tool; PemanggilLlmAi menjaga anggaran token
 * panggilan chat; PembacaFotoAi membaca gambar tanpa tool; PenjalanToolAi menjalankan tool
 * call dengan penjagaan server (baca ber-scope, tulis hanya AiDraft); PenyusunBalasanAi
 * menyusun balasan server dan menyaring jawaban model; PencatatPesanAi menutup interaksi
 * dan menulis log aman per pesan.
 *
 * LLM gagal atau tidak tersedia menjadi balasan ramah per kategori plus fallback formulir
 * manual; draf yang sudah dibuat sebelum galat tetap ditawarkan. Batas 429 token per menit
 * tanpa draf dapat menunda pesan untuk diproses ulang (AiReply tunda).
 */
class AiAgentService
{
    /** Balasan server setelah draf dari foto terbentuk (loop berhenti tanpa iterasi ringkasan LLM). */
    public const PESAN_DRAF_FOTO = 'Draf dari foto sudah disiapkan. Periksa lalu simpan; data BELUM disimpan.';

    /** Penutup ringkasan draf (jalur teks/suara) yang disusun server, menggantikan jawaban teks model. */
    public const PESAN_DRAF = 'Data BELUM disimpan. Periksa lalu konfirmasi lewat tombol yang muncul.';

    /**
     * Balasan JUJUR server bila tidak ada AiDraft baru pada giliran ini, padahal jawaban model
     * mengklaim draf/data sudah disiapkan atau masih memuat jejak internal. Disertai tombol
     * formulir Mini App.
     */
    public const PESAN_TANPA_DRAF = 'Draf belum dibuat dan tidak ada data yang disimpan. Agen AI belum berhasil menyiapkan draf dari pesan ini. Silakan isi lewat formulir di Mini App, atau kirim ulang dengan keterangan yang lebih jelas.';

    private readonly LlmClient $llm;

    private readonly LoopAgentAi $loop;

    private readonly IntentParser $parser;

    private readonly PencatatPesanAi $pencatat;

    public function __construct(LlmClient $llm, LoopAgentAi $loop, IntentParser $parser, PencatatPesanAi $pencatat)
    {
        $this->llm = $llm;
        $this->loop = $loop;
        $this->parser = $parser;
        $this->pencatat = $pencatat;
    }

    /**
     * Jeda release job untuk 429 token per menit: Retry-After penyedia (+1 dtk), atau
     * jeda_bawaan (60) bila tidak ada. Null berarti tidak diulang: Retry-After melebihi
     * ai.retry_429.retry_after_maks (90) menjadi pesan ramah langsung.
     */
    public static function jedaUlang(LlmException $e): ?int
    {
        $maks = max(1, (int) config('ai.retry_429.retry_after_maks', 90));

        if ($e->retryAfter === null || $e->retryAfter <= 0) {
            return max(1, (int) config('ai.retry_429.jeda_bawaan', 60));
        }

        return $e->retryAfter > $maks ? null : (int) ceil($e->retryAfter) + 1;
    }

    /**
     * False bila klien aktif membaca gambar lewat model vision terpisah yang belum
     * dikonfigurasi (LLM_VISION_MODEL kosong): AiChatHandler membalas ramah SEBELUM mengunduh
     * foto (D6). Klien tanpa SupportsVision (Anthropic, Fake) menerima gambar langsung.
     */
    public function acceptsImages(): bool
    {
        return ! $this->llm instanceof SupportsVision || $this->llm->supportsVision();
    }

    public function handle(User $user, AiInput $input, ?PercobaanAi $percobaan = null): AiReply
    {
        $konteks = new KonteksPesanAi($user, $input, $percobaan ?? new PercobaanAi);
        $konteks->llm = $this->llm;

        if (! $user->canAuthenticate()) {
            return new AiReply('Akun Anda nonaktif. Hubungi Admin SPPG.', fallback: true);
        }

        $konteks->siapkanInteraksi($this->llm->modelName());

        try {
            $awal = $this->periksaAwal($konteks);

            if ($awal !== null) {
                return $awal;
            }

            return ActingUser::run($user, fn () => $this->loop->jalankan($konteks));
        } catch (LlmException $e) {
            return $this->tanganiGalatLlm($konteks, $e);
        } catch (Throwable $e) {
            report($e);

            return $this->pencatat->finish($konteks, HasilAi::Gagal, class_basename($e), new AiReply(
                'Maaf, terjadi kesalahan saat memproses pesan. Silakan isi lewat formulir di Mini App.',
                fallback: true,
                interactionId: $konteks->idInteraksi(),
            ));
        }
    }

    /**
     * Pemeriksaan sebelum loop: batas laju pengguna, SPPG aktif investor, dan masukan kosong
     * setelah dibersihkan. Balasan non-null berarti pesan berhenti di sini.
     */
    private function periksaAwal(KonteksPesanAi $konteks): ?AiReply
    {
        $user = $konteks->user;

        if (! $this->withinRateLimit($user)) {
            return $this->balasanAwal($konteks, 'rate_limited', 'Batas penggunaan Agen AI tercapai. Coba lagi nanti atau isi formulir di Mini App.');
        }

        // Investor (R-06a) di chat bot tidak mengirim header SPPG aktif: hanya boleh bila SPPG-nya satu.
        if ($user->isInvestor() && $user->sppgAktifId() === null) {
            return $this->balasanAwal($konteks, 'sppg_aktif_belum_dipilih', 'Anda memiliki lebih dari satu SPPG (atau belum terhubung ke SPPG). Buka Mini App dan pilih SPPG aktif untuk melihat datanya.');
        }

        ['input' => $input] = $konteks->bahanPesanPengguna();
        $bersih = $this->parser->sanitize($input->text, (int) config('ai.agent.max_input_chars', 2000));

        if ($konteks->terapkanTeksBersih($bersih)) {
            return $this->balasanAwal($konteks, 'masukan_kosong', 'Silakan ketik permintaan Anda, kirim foto nota, atau pesan suara.', false);
        }

        return null;
    }

    /** Balasan penolakan pemeriksaan awal yang menutup interaksi pesan ini. */
    private function balasanAwal(KonteksPesanAi $konteks, string $kode, string $pesan, bool $fallback = true): AiReply
    {
        return $this->pencatat->finish($konteks, HasilAi::Ditolak, $kode, new AiReply(
            $pesan,
            fallback: $fallback,
            interactionId: $konteks->idInteraksi(),
        ));
    }

    /**
     * Galat penyedia yang lolos dari loop: 429 token per menit tanpa draf ditunda untuk
     * diproses ulang (job di-release, tanpa balasan selain pemberitahuan sedang diproses),
     * selain itu balasan ramah per kategori. Hanya kategori, status HTTP, dan kode detail
     * yang dicatat (tanpa isi respons/kunci, D5).
     */
    private function tanganiGalatLlm(KonteksPesanAi $konteks, LlmException $e): AiReply
    {
        $percobaan = $konteks->percobaan;
        $detik = $percobaan->bolehTunda && $e->tokenPerMenit() ? self::jedaUlang($e) : null;

        if ($detik !== null) {
            $konteks->catat('tertunda_detik', $detik);

            return $this->pencatat->finish($konteks, HasilAi::Fallback, $e->logLabel().' tertunda', new AiReply(
                '',
                interactionId: $konteks->idInteraksi(),
                tunda: new TundaAi($detik, (int) $konteks->idInteraksi(), $konteks->teksVision ?? $percobaan->teksVision),
            ));
        }

        return $this->pencatat->finish($konteks, HasilAi::Fallback, $e->logLabel(), new AiReply(
            $e->tokenPerMenit() && $percobaan->ulang() ? LlmException::PESAN_RAMAI_SETELAH_ULANG : $e->friendlyMessage(),
            fallback: true,
            interactionId: $konteks->idInteraksi(),
        ));
    }

    /**
     * Pelindung token global untuk foto, dicek AiChatHandler SEBELUM foto diunduh (tanpa
     * menghitung). Lihat PembacaFotoAi::cekAnggaranGambar.
     *
     * @throws LlmException
     */
    public function cekAnggaranGambar(): void
    {
        $this->loop->cekAnggaranGambar($this->llm);
    }

    /**
     * True bila batas laju AI pengguna sudah tercapai (TANPA menghitung). Dipakai
     * AiChatHandler sebelum mengunduh foto / mentranskripsi suara agar biaya media tidak
     * terjadi untuk pesan yang pasti ditolak.
     */
    public function batasLajuTercapai(User $user): bool
    {
        $id = $user->getKey();

        return RateLimiter::tooManyAttempts("ai:m:{$id}", max(1, (int) config('ai.rate_limit.per_minute', 20)))
            || RateLimiter::tooManyAttempts("ai:h:{$id}", max(1, (int) config('ai.rate_limit.per_hour', 30)));
    }

    private function withinRateLimit(User $user): bool
    {
        $id = $user->getKey();
        $perMinute = max(1, (int) config('ai.rate_limit.per_minute', 20));
        $perHour = max(1, (int) config('ai.rate_limit.per_hour', 30));

        if (RateLimiter::tooManyAttempts("ai:m:{$id}", $perMinute) || RateLimiter::tooManyAttempts("ai:h:{$id}", $perHour)) {
            return false;
        }

        RateLimiter::hit("ai:m:{$id}", 60);
        RateLimiter::hit("ai:h:{$id}", 3600);

        return true;
    }

    /**
     * Penanda Markdown mentah dari jawaban LLM dibuang (balasan dikirim tanpa parse_mode, jadi
     * penanda akan tampil apa adanya): tebal, kode, blok kode, heading, dan miring berpasangan.
     * Isi teks tetap; tanda hubung daftar dan tanda bintang tunggal dipertahankan.
     */
    public static function tanpaMarkdown(string $text): string
    {
        $text = (string) preg_replace('/^[ \t]*```[^\n]*\n?/mu', '', $text);
        $text = (string) preg_replace('/^[ \t]{0,3}#{1,6}[ \t]+/mu', '', $text);
        $text = (string) preg_replace('/\*\*(?=\S)(.+?)(?<=\S)\*\*/su', '$1', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}_])__(?=\S)(.+?)(?<=\S)__(?![\p{L}\p{N}_])/su', '$1', $text);
        $text = (string) preg_replace('/`([^`\n]+)`/u', '$1', $text);
        $text = (string) preg_replace('/(?<![\p{L}\p{N}*])\*(?=[^\s*])([^*\n]+?)(?<=[^\s*])\*(?![\p{L}\p{N}*])/u', '$1', $text);

        return str_replace(['**', '```'], '', $text);
    }
}
