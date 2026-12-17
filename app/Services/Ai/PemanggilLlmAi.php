<?php

namespace App\Services\Ai;

use App\Services\Ai\Llm\JalurSkema;
use App\Services\Ai\Llm\LlmException;
use App\Services\Ai\Llm\LlmResponse;
use Illuminate\Support\Facades\Log;

/**
 * Satu panggilan chat model teks untuk satu pesan Agen AI, melewati anggaran token per pesan
 * dan pelindung token global sebelum penyedia dipanggil.
 */
final class PemanggilLlmAi
{
    /** Sisa anggaran waktu minimum (detik) untuk mengulang setelah tool_use_failed. */
    public const MIN_SISA_ULANG = 5.0;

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
     * Panggilan chat dari keadaan konteks (prompt sistem, riwayat, skema tool). Penyedia
     * menolak tool call buatan model (Groq HTTP 400 tool_use_failed, mis. argumen tidak cocok
     * skema) diulang SEKALI per pesan dengan catatan perbaikan singkat di prompt sistem. Aman
     * diulang: penolakan terjadi sebelum ada tool yang dijalankan, jadi tidak ada draf ganda;
     * riwayat pesan tidak diubah (pesan pengguna tidak digandakan, failed_generation tidak
     * dikirim balik). Setiap galat penyedia dicatat aman oleh PencatatPesanAi. Masih gagal
     * setelah ulang dilempar ke pemanggil (loop membuat draf perlu diperbaiki bila bisa).
     *
     * @throws LlmException
     */
    public function chat(KonteksPesanAi $konteks, ?string $catatanUlang = null): LlmResponse
    {
        ['system' => $system, 'messages' => $messages, 'schemas' => $schemas, 'model' => $model,
            'deadline' => $deadline, 'tanpaUlang' => $tanpaUlang, 'llm' => $llm] = $konteks->bahanChat($catatanUlang);
        $estimate = TokenBudget::estimateRequest($system, $messages, $schemas);
        $this->cekAnggaranPesan($konteks, $estimate);
        $this->budget->check($model, $estimate);
        $this->catatMediaTerkirim($konteks, $messages);

        try {
            $response = $llm->chat($messages, $schemas, ['system' => $system, 'deadline' => $deadline] + ($tanpaUlang ? ['tanpa_ulang' => true] : []));
        } catch (LlmException $e) {
            return $this->tanganiGalatChat($konteks, $e, $estimate);
        }

        $this->pencatat->recordUsage($konteks, $response, $estimate);
        $used = $response->inputTokens + $response->outputTokens;
        $konteks->catatTokenPesan($used > 0 ? $used : $estimate);

        return $response;
    }

    /**
     * Galat penyedia pada panggilan chat: dicatat aman, prompt yang sudah diproses penyedia
     * dihitung ke anggaran, lalu diulang sekali bila tool_use_failed dan waktu masih cukup.
     *
     * @throws LlmException
     */
    private function tanganiGalatChat(KonteksPesanAi $konteks, LlmException $e, int $estimate): LlmResponse
    {
        $schemas = $konteks->schemas;
        $skemaTool = $e->tool === null ? null : collect($schemas)->firstWhere('name', $e->tool);
        $nama = is_array($skemaTool['input_schema'] ?? null) ? JalurSkema::namaProperti($skemaTool['input_schema']) : [];
        $jumlahSkema = count($schemas);
        $ulang = $e->toolGagal() && ! $konteks->sudahUlang && $konteks->deadline - microtime(true) >= self::MIN_SISA_ULANG;
        $this->pencatat->catatGalatLlm($e, $konteks, ['tahap' => 'chat', 'estimasi' => $estimate, 'toolDitawarkan' => $jumlahSkema, 'diulang' => $ulang]);

        if ($e->toolGagal()) {
            // Prompt sudah diproses penyedia: estimasi dihitung ke pelindung token global dan anggaran pesan.
            $this->budget->record($konteks->model, $estimate);
            $konteks->catatTokenPesan($estimate);
        }

        if (! $ulang) {
            throw $e;
        }

        $konteks->sudahUlang = true;
        $konteks->catat('ulang_tool_gagal', 1);

        return $this->chat($konteks, $this->parser->catatanToolGagal($e->tool, $e->jalur, $nama));
    }

    /**
     * Anggaran token TOTAL satu pesan ke model teks (ai.agent.token_per_pesan; 0 = nonaktif):
     * pemakaian panggilan sebelumnya (usage nyata, atau estimasi) + estimasi panggilan ini.
     * Melampaui berarti LlmException terlalu_besar (anggaran_pesan) TANPA memanggil penyedia;
     * loop menawarkan draf yang sudah ada, selain itu balasan permintaan terlalu besar.
     *
     * @throws LlmException
     */
    private function cekAnggaranPesan(KonteksPesanAi $konteks, int $estimate): void
    {
        $batas = max(0, (int) config('ai.agent.token_per_pesan', 0));
        $terpakai = (int) $konteks->nilaiLog('token_pesan', 0);

        if ($batas === 0 || $terpakai + $estimate <= $batas) {
            return;
        }

        $anggaran = ['terpakai' => $terpakai, 'estimasi' => $estimate, 'batas' => $batas];
        $konteks->catat('anggaran_pesan', $anggaran);
        Log::info('ai.anggaran_pesan', [
            'interaksi_id' => $konteks->idInteraksi(),
            'model' => mb_substr($konteks->model, 0, 100),
            'iterasi' => (int) $konteks->nilaiLog('iterasi', 0),
        ] + $anggaran);

        throw LlmException::tooLarge('anggaran_pesan');
    }

    /**
     * Klien tanpa vision terpisah (Anthropic): gambar ikut panggilan chat ini, jadi media
     * benar-benar terkirim ke penyedia dan pemberitahuan privasi boleh dicatat.
     *
     * @param  list<array<string, mixed>>  $messages
     */
    private function catatMediaTerkirim(KonteksPesanAi $konteks, array $messages): void
    {
        foreach ($messages as $itemPesan) {
            if (($itemPesan['images'] ?? []) !== []) {
                $konteks->catat('media_terkirim', true);
            }
        }
    }
}
