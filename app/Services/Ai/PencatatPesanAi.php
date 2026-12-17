<?php

namespace App\Services\Ai;

use App\Enums\HasilAi;
use App\Services\Ai\Llm\LlmException;
use App\Services\Ai\Llm\LlmResponse;
use App\Services\Ai\Tools\ToolResult;
use Illuminate\Support\Facades\Log;

/**
 * Pencatatan satu pesan Agen AI: penutup interaksi (hasil, latensi, jejak tool), satu baris log
 * aman per pesan, jejak pemanggilan tool, log galat penyedia, dan pemakaian token.
 * Tidak pernah mencatat isi pesan, argumen mentah, atau rahasia.
 */
final class PencatatPesanAi
{
    private readonly TokenBudget $budget;

    public function __construct(TokenBudget $budget)
    {
        $this->budget = $budget;
    }

    /** Tutup interaksi pesan ini dengan hasil akhir dan balasannya. */
    public function finish(KonteksPesanAi $konteks, HasilAi $hasil, ?string $error, AiReply $reply): AiReply
    {
        $log = $konteks->log;
        $names = array_values(array_unique(array_column($log['tools'], 'nama')));

        if (($log['media_terkirim'] ?? false) === true && ! $reply->mediaTerkirim) {
            $reply = $reply->denganMediaTerkirim();
        }

        $interaction = $konteks->interaction;
        $interaction->forceFill([
            'tool_name' => $names === [] ? null : mb_substr(implode(',', $names), 0, 100),
            'argumen' => $log,
            'latensi_ms' => (int) round((microtime(true) - $konteks->started) * 1000),
            'hasil' => $hasil,
            'error' => $error === null ? null : mb_substr($error, 0, 500),
        ])->save();

        $this->logPesan($konteks, $hasil, $error, $reply);

        return $reply;
    }

    /**
     * SATU baris log per pesan Agen AI (ai.pesan): hasil, jumlah iterasi, token terpakai
     * (angka), jenis masukan, sumber balasan, dan kode galat bertipe tetap. Tanpa isi pesan,
     * hasil baca foto, nama, argumen, atau JSON (UU PDP). Level dari config ai.agent.log_level.
     */
    private function logPesan(KonteksPesanAi $konteks, HasilAi $hasil, ?string $error, AiReply $reply): void
    {
        $interaction = $konteks->interaction;
        $jenis = $interaction?->jenis_input;
        $isi = $this->isiLogPesan($konteks, $hasil, $error, $reply);
        $isi['interaksi_id'] = $konteks->idInteraksi();
        $isi['jenis'] = $jenis instanceof \BackedEnum ? $jenis->value : (is_string($jenis) ? mb_substr($jenis, 0, 16) : null);

        Log::log($this->levelLog(), 'ai.pesan', array_filter($isi, fn ($nilai) => $nilai !== null));
    }

    /** Isi baris log pesan selain id dan jenis interaksi (angka dan kode tetap saja). */
    private function isiLogPesan(KonteksPesanAi $konteks, HasilAi $hasil, ?string $error, AiReply $reply): array
    {
        $log = $konteks->log;
        $log += ['iterasi' => 0, 'token_pesan' => 0, 'token_vision' => [], 'balasan' => null];
        ['iterasi' => $iterasi, 'token_pesan' => $token, 'token_vision' => $vision, 'balasan' => $balasan] = $log;
        $vision = (array) $vision;
        $vision += ['masuk' => 0, 'keluar' => 0];
        ['masuk' => $tokenMasuk, 'keluar' => $tokenKeluar] = $vision;
        $drafts = $reply->drafts;

        return [
            'hasil' => $this->statusLog($reply, $hasil, $error),
            'iterasi' => (int) $iterasi,
            'token' => (int) $token,
            'token_vision' => (int) $tokenMasuk + (int) $tokenKeluar,
            'draf' => count($drafts),
            'balasan' => $balasan ?? ($error === null && $drafts === [] ? 'model' : 'server'),
            'ditunda' => $reply->tunda !== null ? 1 : null,
            'koreksi' => isset($log['koreksi_tool_teks']) ? 1 : null,
            'disaring' => isset($log['balasan_disaring']) ? (int) $log['balasan_disaring'] : null,
            // Kode tetap buatan server (kategori LLM / nama kelas / label tanpa_draf); tanpa isi pesan.
            'kode' => $error === null ? null : mb_substr((string) preg_replace('/[^A-Za-z0-9_:=() .-]/', '', $error), 0, 80),
        ];
    }

    /** Kategori hasil untuk log pesan: draf dibuat, galat, atau tanpa draf. */
    private function statusLog(AiReply $reply, HasilAi $hasil, ?string $error): string
    {
        return match (true) {
            $reply->drafts !== [] => 'draf_dibuat',
            $hasil === HasilAi::Gagal || ($error !== null && str_starts_with($error, 'llm:')) => 'galat',
            default => 'tanpa_draf',
        };
    }

    private function levelLog(): string
    {
        $level = (string) config('ai.agent.log_level', 'info');

        return in_array($level, ['debug', 'info', 'notice', 'warning', 'error'], true) ? $level : 'info';
    }

    /**
     * Catat jejak tool (argumen diminimalkan: nilai teks dipotong, kunci rahasia disamarkan).
     *
     * @param  array{argumen: array<string, mixed>, dibuang?: list<string>}  $jejak  argumen yang
     *                                                                               boleh dicatat dan nama argumen terlindungi yang dibuang server
     */
    public function catatTool(KonteksPesanAi $konteks, string $name, ToolResult $result, array $jejak): ToolResult
    {
        $jejak += ['dibuang' => []];
        ['argumen' => $arguments, 'dibuang' => $stripped] = $jejak;
        $log = &$konteks->log;

        if (count($log['tools']) < 20) {
            $log['tools'][] = array_filter([
                'nama' => mb_substr($name, 0, 64),
                'status' => $result->status,
                'argumen' => $this->redact($arguments),
                'argumen_dibuang' => $stripped,
                'draf' => $result->draft?->uuid,
            ], fn ($nilai) => $nilai !== [] && $nilai !== null);
        }

        return $result;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function redact(array $arguments, int $depth = 0): array
    {
        $out = [];

        foreach ($arguments as $key => $value) {
            if (is_string($key) && preg_match('/token|password|sandi|secret|api_key|nik/i', $key) === 1) {
                $out[$key] = '***';
            } elseif (is_array($value)) {
                $out[$key] = $depth >= 3 ? '[...]' : $this->redact($value, $depth + 1);
            } elseif (is_string($value)) {
                $out[$key] = mb_substr($value, 0, 120);
            } else {
                $out[$key] = $value;
            }
        }

        return $out;
    }

    /**
     * Log galat LLM yang AMAN (kanal default, nama ai.llm_galat): status HTTP, kode/tipe galat
     * penyedia, nama tool yang ditolak (hanya tool yang dikirim), path argumen tanpa nilai,
     * estimasi token, kelas exception. Tidak memuat isi pesan pengguna, argumen tool,
     * failed_generation, initData, token, atau kunci.
     *
     * @param  array{tahap: string, estimasi: int, toolDitawarkan: int, diulang: bool}  $detail
     */
    public function catatGalatLlm(LlmException $e, KonteksPesanAi $konteks, array $detail): void
    {
        ['tahap' => $tahap, 'estimasi' => $estimasi, 'toolDitawarkan' => $toolDitawarkan, 'diulang' => $diulang] = $detail;
        $interaction = $konteks->interaction;

        Log::warning('ai.llm_galat', [
            'interaksi_id' => $konteks->idInteraksi(),
            'user_id' => $interaction?->user_id,
            'model' => mb_substr($konteks->modelAktif, 0, 100),
            'tahap' => $tahap,
            'iterasi' => (int) $konteks->nilaiLog('iterasi', 0),
            'estimasi_token' => $estimasi,
            'tool_ditawarkan' => $toolDitawarkan,
            'diulang' => $diulang,
        ] + $e->konteksLog());
    }

    /**
     * Catat pemakaian token (angka saja, tanpa isi prompt) ke log interaksi dan pelindung
     * token global. Model yang dicatat adalah model aktif konteks (teks atau vision).
     */
    public function recordUsage(KonteksPesanAi $konteks, LlmResponse $response, int $estimate, string $key = 'token'): void
    {
        $masuk = $response->inputTokens;
        $keluar = $response->outputTokens;
        $used = $masuk + $keluar;
        $this->budget->record($konteks->modelAktif, $used > 0 ? $used : $estimate);

        $sebelumnya = (array) $konteks->nilaiLog($key, []);
        $konteks->catat($key, [
            'masuk' => (int) ($sebelumnya['masuk'] ?? 0) + $masuk,
            'keluar' => (int) ($sebelumnya['keluar'] ?? 0) + $keluar,
            'estimasi' => (int) ($sebelumnya['estimasi'] ?? 0) + $estimate,
        ]);
    }
}
