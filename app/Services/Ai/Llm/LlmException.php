<?php

namespace App\Services\Ai\Llm;

use RuntimeException;

/**
 * Galat penyedia LLM (timeout, kuota, respons rusak, belum dikonfigurasi). Pesan aman untuk
 * dicatat: tidak memuat kunci API, isi percakapan, header, maupun body respons penyedia.
 *
 * - category: kode kategori stabil (lihat konstanta) untuk memilih balasan ramah;
 * - status: kode HTTP penyedia bila ada (angka saja);
 * - detail: kode singkat buatan sistem (mis. 'timeout', 'redirect'), bukan teks dari penyedia.
 * - kodePenyedia/tipePenyedia/tool/masalah/jalur: ringkasan galat penyedia yang disaring ketat (pola karakter
 *   terbatas; nama tool hanya bila termasuk tool yang dikirim); pesan mentah & failed_generation tidak disimpan.
 * Yang disimpan ke ai_interactions hanya logLabel() (kategori + status + detail); log aplikasi memakai konteksLog().
 */
class LlmException extends RuntimeException
{
    public const KONFIGURASI = 'konfigurasi';

    public const KUOTA = 'kuota';

    public const TERLALU_BESAR = 'terlalu_besar';

    public const SIBUK = 'sibuk';

    public const TIDAK_TERSEDIA = 'tidak_tersedia';

    public const RESPONS_RUSAK = 'respons_rusak';

    public const GAMBAR_TIDAK_DIDUKUNG = 'gambar_tidak_didukung';

    public const GAMBAR_GAGAL = 'gambar_gagal';

    /** Model vision (LLM_VISION_MODEL) tidak ada/dihentikan penyedia (404, model_not_found, model_decommissioned). */
    public const VISION_TIDAK_TERSEDIA = 'vision_tidak_tersedia';

    /** Model vision melaporkan tulisan buram/tidak terbaca (penanda [TIDAK_TERBACA]). */
    public const GAMBAR_BURAM = 'gambar_buram';

    /** Foto bukan nota/surat jalan dan tanpa keterangan (penanda [BUKAN_DOKUMEN]). */
    public const BUKAN_DOKUMEN = 'bukan_dokumen';

    /** error.code penyedia yang berarti model tidak ada / tidak aktif lagi (pola Groq/OpenAI). */
    public const KODE_MODEL_TIDAK_ADA = ['model_not_found', 'model_decommissioned', 'model_not_available', 'model_not_active'];

    /** Penyedia menolak tool call buatan model (Groq HTTP 400 `tool_use_failed`); agen boleh mengulang SEKALI. */
    public const TOOL_GAGAL = 'tool_gagal';

    public const KODE_TOOL_GAGAL = 'tool_use_failed';

    public readonly string $category;

    public readonly ?int $status;

    public readonly ?string $detail;

    public readonly ?string $kodePenyedia;

    public readonly ?string $tipePenyedia;

    public readonly ?string $tool;

    /** @var list<string> */
    public readonly array $masalah;

    /** @var list<string> */
    public readonly array $jalur;

    /** @var array<string, mixed>|null */
    public readonly ?array $argumenGagal;

    public readonly ?string $batas;

    public readonly ?float $retryAfter;

    public function __construct(
        IntiGalatLlm $inti = new IntiGalatLlm,
        ?DetailGalatPenyedia $penyedia = null,
        ?BatasLajuLlm $batasLaju = null,
    ) {
        parent::__construct($inti->message);
        $penyedia ??= new DetailGalatPenyedia;
        $batasLaju ??= new BatasLajuLlm;
        $toolDitolak = $penyedia->toolDitolak ?? new RingkasanToolDitolak;
        $this->category = $inti->category;
        $this->status = $inti->status;
        $this->detail = $inti->detail;
        $this->kodePenyedia = $penyedia->kode;
        $this->tipePenyedia = $penyedia->tipe;
        $this->tool = $toolDitolak->tool;
        $this->masalah = $toolDitolak->masalah;
        $this->jalur = $toolDitolak->jalur;
        $this->argumenGagal = $toolDitolak->argumen;
        $this->batas = $batasLaju->batas;
        $this->retryAfter = $batasLaju->retryAfter;
    }

    /** Jenis batas laju penyedia dari pesan galat 429/413 (kosakata tetap; pesan mentah tidak disimpan). */
    public const BATAS_TPM = 'tpm';

    public const BATAS_TPD = 'tpd';

    public const BATAS_RPM = 'rpm';

    public const BATAS_RPD = 'rpd';

    /** error.code penyedia untuk konteks/permintaan yang melebihi batas model. */
    public const KODE_TERLALU_BESAR = ['context_length_exceeded', 'request_too_large'];

    /**
     * 429 penyedia yang JELAS karena token per menit (pesan "tokens per minute"/"(TPM)" -> batas tpm): aman diulang
     * dengan jeda (release job). error.type "tokens" saja TIDAK cukup (Groq memakainya juga untuk TPD). 429 requests
     * (RPM) / harian (TPD/RPD) / tanpa keterangan jenis = bukan (langsung pesan ramah).
     */
    public function tokenPerMenit(): bool
    {
        return $this->status === 429 && $this->category === self::SIBUK && $this->batas === self::BATAS_TPM;
    }

    /** Pesan "sedang ramai" setelah percobaan ulang otomatis habis. */
    public const PESAN_RAMAI_SETELAH_ULANG = 'Sedang ramai: pesan Anda sudah dicoba diproses ulang otomatis, tetapi layanan AI masih penuh. Coba lagi beberapa menit lagi, atau isi lewat formulir di Mini App.';

    /**
     * Dari status HTTP + ringkasan galat penyedia yang SUDAH disaring (lihat OpenAiCompatibleLlmClient::infoGalat):
     * hanya kode/tipe/nama tool/path, tanpa pesan mentah, failed_generation, atau isi percakapan.
     *
     * @param  array{kode?: string|null, tipe?: string|null, tool?: string|null, masalah?: list<string>, jalur?: list<string>, argumen?: array<string, mixed>, batas?: string, coba_lagi?: float}  $info
     */
    public static function fromProvider(int $status, ?float $retryAfterSeconds, array $info): self
    {
        $kode = $info['kode'] ?? null;
        $batas = $info['batas'] ?? null;
        // Header Retry-After diutamakan; bila tidak ada, "try again in Xs" dari pesan penyedia (angka saja).
        $retryAfterSeconds ??= isset($info['coba_lagi']) ? (float) $info['coba_lagi'] : null;
        // 429 yang jelas per MENIT tetap "sibuk" walau Retry-After > 60 (batas panjang ditangani retry_after_maks).
        $dasar = self::fromStatus($status, $status === 429 && $batas === self::BATAS_TPM ? null : $retryAfterSeconds);

        [$tipe, $tool, $masalah, $jalur, $argumen] = KategoriGalatPenyedia::infoTool($info);

        if ($status === 400 && $kode === self::KODE_TOOL_GAGAL) {
            return new self(new IntiGalatLlm('Penyedia LLM menolak tool call model (HTTP 400).', self::TOOL_GAGAL, $status, self::KODE_TOOL_GAGAL),
                new DetailGalatPenyedia($kode, $tipe, new RingkasanToolDitolak($tool, $masalah, $jalur, $argumen)));
        }

        $kategori = KategoriGalatPenyedia::dari($status, $kode, $batas, $dasar->category);

        return new self(new IntiGalatLlm($dasar->getMessage(), $kategori, $status, $dasar->detail),
            new DetailGalatPenyedia($kode, $tipe, new RingkasanToolDitolak($tool, $masalah, $jalur)),
            new BatasLajuLlm($batas, $retryAfterSeconds));
    }

    public function toolGagal(): bool
    {
        return $this->category === self::TOOL_GAGAL;
    }

    /** True bila penyedia menyatakan model yang diminta tidak ada / sudah dihentikan (HTTP 404 atau kode model_*). */
    public function modelTidakAda(): bool
    {
        return $this->status === 404 || in_array($this->kodePenyedia, self::KODE_MODEL_TIDAK_ADA, true);
    }

    /**
     * Galat dari jalur baca gambar (model vision) dipetakan ke kategori yang ramah untuk foto: model tidak ada ->
     * VISION_TIDAK_TERSEDIA; sibuk/kuota/konfigurasi/terlalu besar tetap; selain itu "foto tidak dapat dibaca".
     */
    public static function untukVision(self $e): self
    {
        if ($e->modelTidakAda()) {
            return new self(new IntiGalatLlm('Model vision tidak tersedia di penyedia.', self::VISION_TIDAK_TERSEDIA, $e->status, 'model_tidak_ada'),
                new DetailGalatPenyedia($e->kodePenyedia, $e->tipePenyedia));
        }

        return in_array($e->category, [self::SIBUK, self::KUOTA, self::KONFIGURASI, self::TERLALU_BESAR, self::GAMBAR_TIDAK_DIDUKUNG, self::VISION_TIDAK_TERSEDIA, self::GAMBAR_BURAM, self::BUKAN_DOKUMEN], true)
            ? $e
            : self::visionFailed($e);
    }

    /** Konfigurasi: batas token per menit/hari lebih kecil dari biaya SATU gambar (tidak akan pernah cukup). */
    public static function anggaranGambarTidakCukup(): self
    {
        return new self(new IntiGalatLlm('Batas token Agen AI lebih kecil dari biaya satu gambar (konfigurasi).', self::VISION_TIDAK_TERSEDIA, null, 'batas_token_gambar'));
    }

    public static function fotoBuram(): self
    {
        return new self(new IntiGalatLlm('Tulisan pada foto tidak terbaca.', self::GAMBAR_BURAM, null, 'tidak_terbaca'));
    }

    public static function bukanDokumen(): self
    {
        return new self(new IntiGalatLlm('Foto bukan dokumen dan tanpa keterangan.', self::BUKAN_DOKUMEN, null, 'bukan_dokumen'));
    }

    /**
     * Konteks log aman (Log::warning 'ai.llm_galat'): angka, kode, dan nama saja.
     *
     * @return array<string, mixed>
     */
    public function konteksLog(): array
    {
        return array_filter([
            'kategori' => $this->category,
            'status' => $this->status,
            'detail' => $this->detail,
            'kode_penyedia' => $this->kodePenyedia,
            'tipe_penyedia' => $this->tipePenyedia,
            'tool' => $this->tool,
            'masalah' => $this->masalah,
            'jalur' => $this->jalur,
            'batas' => $this->batas,
            'retry_after' => $this->retryAfter,
            'kelas' => class_basename($this),
        ], fn ($v) => $v !== null && $v !== []);
    }

    public static function notConfigured(): self
    {
        return new self(new IntiGalatLlm('Agen AI belum dikonfigurasi.', self::KONFIGURASI, null, 'belum_dikonfigurasi'));
    }

    /** Kategori dari status HTTP penyedia (body respons sengaja tidak dibaca). */
    public static function fromStatus(int $status, ?float $retryAfterSeconds = null): self
    {
        $category = match (true) {
            $status === 401, $status === 403, $status === 404 => self::KONFIGURASI,
            $status === 402 => self::KUOTA,
            $status === 413 => self::TERLALU_BESAR,
            // Retry-After panjang pada 429 = batas harian penyedia habis, bukan lonjakan sesaat.
            $status === 429 => $retryAfterSeconds !== null && $retryAfterSeconds > 60 ? self::KUOTA : self::SIBUK,
            $status >= 300 && $status < 400 => self::TIDAK_TERSEDIA,
            default => self::TIDAK_TERSEDIA,
        };

        $detail = $status >= 300 && $status < 400 ? 'redirect' : null;

        return new self(new IntiGalatLlm('Layanan LLM menolak permintaan (HTTP '.$status.').', $category, $status, $detail));
    }

    public static function timeout(): self
    {
        return new self(new IntiGalatLlm('Layanan LLM tidak dapat dihubungi (timeout/koneksi).', self::TIDAK_TERSEDIA, null, 'timeout'));
    }

    public static function invalidResponse(): self
    {
        return new self(new IntiGalatLlm('Respons layanan LLM tidak dapat dibaca.', self::RESPONS_RUSAK, null, 'json'));
    }

    /** Pelindung token global (bukan dari penyedia): sistem menolak sebelum memanggil penyedia. */
    public static function busy(string $detail = 'token_per_menit'): self
    {
        return new self(new IntiGalatLlm('Pelindung token Agen AI aktif.', self::SIBUK, null, $detail));
    }

    public static function quota(string $detail = 'token_per_hari'): self
    {
        return new self(new IntiGalatLlm('Kuota token Agen AI habis.', self::KUOTA, null, $detail));
    }

    public static function tooLarge(string $detail): self
    {
        return new self(new IntiGalatLlm('Masukan terlalu besar untuk layanan LLM.', self::TERLALU_BESAR, null, $detail));
    }

    public static function visionUnsupported(): self
    {
        return new self(new IntiGalatLlm('Membaca gambar tidak didukung penyedia aktif.', self::GAMBAR_TIDAK_DIDUKUNG, null, 'vision_kosong'));
    }

    public static function visionFailed(?self $previous = null): self
    {
        return new self(new IntiGalatLlm('Gambar tidak dapat dibaca.', self::GAMBAR_GAGAL, $previous?->status, $previous?->category ?? 'kosong'));
    }

    /** Balasan untuk pengguna Telegram (teks polos, selalu mengarahkan ke formulir manual). */
    public function friendlyMessage(): string
    {
        return PesanRamahLlm::dariKategori($this->category);
    }

    /** Label aman untuk kolom ai_interactions.error: kategori, status HTTP, dan kode detail saja. */
    public function logLabel(): string
    {
        return 'llm:'.$this->category
            .($this->status !== null ? ' http='.$this->status : '')
            .($this->detail !== null ? ' ('.$this->detail.')' : '');
    }
}
