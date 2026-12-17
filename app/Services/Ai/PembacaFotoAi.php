<?php

namespace App\Services\Ai;

use App\Services\Ai\Foto\NotaPembelian;
use App\Services\Ai\Llm\LlmClient;
use App\Services\Ai\Llm\LlmException;
use App\Services\Ai\Llm\SupportsVision;
use Illuminate\Support\Facades\Log;

/**
 * Tahap 1 vision pesan foto (D6): model vision TANPA tool menyalin teks gambar menjadi data
 * tak tepercaya, melewati pelindung token global. Hasil bacanya dibersihkan dan dibungkus
 * nonce oleh IntentParser saat menjadi pesan pengguna.
 */
final class PembacaFotoAi
{
    private readonly IntentParser $parser;

    private readonly TokenBudget $budget;

    private readonly PencatatPesanAi $pencatat;

    public function __construct(IntentParser $parser, TokenBudget $budget, PencatatPesanAi $pencatat)
    {
        $this->parser = $parser;
        $this->budget = $budget;
        $this->pencatat = $pencatat;
    }

    /**
     * Baca gambar pesan ini dengan model vision terpisah. Gagal berarti LlmException ramah.
     *
     * @throws LlmException
     */
    public function baca(KonteksPesanAi $konteks, bool $bacaNota): string
    {
        $vision = $konteks->llm;

        if (! $vision instanceof SupportsVision || ! $vision->supportsVision()) {
            throw LlmException::visionUnsupported();
        }

        $input = $konteks->input;
        $model = (string) $vision->visionModelName();
        $konteks->modelAktif = $model;
        $estimate = $this->estimasiGambar(count($input->images), $bacaNota);
        $this->cekBatasGambar($model, $estimate);
        $this->budget->check($model, $estimate);
        // Mulai di sini gambar dikirim ke penyedia (juga bila panggilan gagal/timeout): privasi boleh dicatat.
        $konteks->catat('media_terkirim', true);

        try {
            // Tanpa retry (opsi tanpa_ulang dipaksa klien): 429 langsung menjadi "Sedang ramai".
            $instruksi = $this->parser->visionInstruction().($bacaNota ? "\n".NotaPembelian::INSTRUKSI : '');
            $response = $vision->readImages($input->images, $instruksi, ['deadline' => $konteks->deadline, 'tanpa_ulang' => true]);
        } catch (LlmException $e) {
            $this->pencatat->catatGalatLlm($e, $konteks, ['tahap' => 'vision', 'estimasi' => $estimate, 'toolDitawarkan' => 0, 'diulang' => false]);
            // Model tidak ada/dihentikan -> arahan Mini App; sibuk/kuota/konfigurasi/terlalu besar tetap; lain = tak terbaca.
            throw LlmException::untukVision($e);
        }

        $this->pencatat->recordUsage($konteks, $response, $estimate, 'token_vision');
        $text = $this->parser->sanitize($response->text, (int) config('ai.agent.max_input_chars', 2000));
        $konteks->catat('panjang_hasil_baca', mb_strlen($text));

        return $this->hasilBacaan($konteks, $text);
    }

    /**
     * Hasil baca vision yang sah sebagai data, atau galat ramah untuk foto tak terbaca dan
     * foto bukan dokumen tanpa keterangan.
     *
     * @throws LlmException
     */
    private function hasilBacaan(KonteksPesanAi $konteks, string $text): string
    {
        if ($text === '' || stripos($text, IntentParser::PENANDA_TIDAK_TERBACA) === 0) {
            $konteks->catat('vision', 'tidak_terbaca');

            throw $text === '' ? LlmException::visionFailed() : LlmException::fotoBuram();
        }

        if (stripos($text, IntentParser::PENANDA_BUKAN_DOKUMEN) === 0) {
            $konteks->catat('vision', 'bukan_dokumen');

            // Tanpa keterangan, foto non-dokumen tidak punya maksud yang jelas: balas ramah tanpa memanggil model teks.
            if (trim($konteks->text) === '') {
                throw LlmException::bukanDokumen();
            }

            $text = 'Bukan dokumen: '.trim(substr($text, strlen(IntentParser::PENANDA_BUKAN_DOKUMEN)));
        }

        return $text;
    }

    /** Estimasi token satu permintaan vision: instruksi + gambar (TokenBudget::imageTokens per gambar). */
    private function estimasiGambar(int $jumlah = 1, bool $bacaNota = false): int
    {
        $instruksi = $this->parser->visionInstruction().($bacaNota ? "\n".NotaPembelian::INSTRUKSI : '');

        return TokenBudget::estimate($instruksi) + max(1, $jumlah) * TokenBudget::imageTokens();
    }

    /**
     * Pelindung token global untuk foto, dicek AiChatHandler SEBELUM foto diunduh (tanpa
     * menghitung): bila sisa kuota menit/hari model vision (atau model teks untuk klien tanpa
     * vision terpisah) tidak cukup untuk satu gambar, LlmException sibuk/kuota dilempar tanpa
     * unduhan maupun panggilan penyedia.
     *
     * @throws LlmException
     */
    public function cekAnggaranGambar(LlmClient $llm): void
    {
        $model = $llm instanceof SupportsVision ? (string) $llm->visionModelName() : $llm->modelName();

        if ($model !== '') {
            $estimate = $this->estimasiGambar();
            $this->cekBatasGambar($model, $estimate);
            $this->budget->check($model, $estimate);
        }
    }

    /**
     * Salah konfigurasi: AI_TOKEN_PER_MINUTE / AI_TOKEN_PER_DAY (> 0) lebih kecil dari biaya
     * SATU gambar, sehingga foto tidak akan pernah lolos. Bukan "sedang ramai": peringatan
     * konfigurasi dicatat (angka saja) dan pengguna diarahkan ke Mini App
     * (kategori vision_tidak_tersedia).
     *
     * @throws LlmException
     */
    private function cekBatasGambar(string $model, int $estimate): void
    {
        foreach (['per_minute' => 'AI_TOKEN_PER_MINUTE', 'per_day' => 'AI_TOKEN_PER_DAY'] as $kunci => $env) {
            $batas = max(0, (int) config("ai.token_budget.{$kunci}", 0));

            if ($batas > 0 && $estimate > $batas) {
                Log::warning('ai.konfigurasi_token_gambar', [
                    'variabel' => $env,
                    'batas_token' => $batas,
                    'estimasi_gambar' => $estimate,
                    'model' => mb_substr($model, 0, 100),
                ]);

                throw LlmException::anggaranGambarTidakCukup();
            }
        }
    }
}
