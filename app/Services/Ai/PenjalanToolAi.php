<?php

namespace App\Services\Ai;

use App\Services\Ai\Drafts\DraftLimitException;
use App\Services\Ai\Drafts\GalatDraf;
use App\Services\Ai\Llm\ToolCall;
use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ArgumentValidator;
use App\Services\Ai\Tools\PemisahArgumen;
use App\Services\Ai\Tools\PenyaringArgumenTerlindungi;
use App\Services\Ai\Tools\ToolException;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\Ai\Tools\ToolResult;
use App\Services\Ai\Tools\WriteDraftTool;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Penjalanan satu tool call model pada satu pesan Agen AI, dengan semua penjagaan server:
 * nama dikenal, tool milik peran pengguna, tool ditawarkan pada pesan ini, argumen JSON sah,
 * argumen terlindungi dibuang, skema argumen valid, baru eksekusi (baca langsung ber-scope,
 * tulis hanya AiDraft).
 */
final class PenjalanToolAi
{
    private readonly ToolRegistry $registry;

    private readonly ArgumentValidator $validator;

    private readonly PencatatPesanAi $pencatat;

    public function __construct(ToolRegistry $registry, ArgumentValidator $validator, PencatatPesanAi $pencatat)
    {
        $this->registry = $registry;
        $this->validator = $validator;
        $this->pencatat = $pencatat;
    }

    /**
     * Jalankan satu tool call. Galat kolom dari penolakan penyedia dan larangan mencatat
     * argumen dibaca dari konteks lalu dikembalikan ke bawaan untuk panggilan berikut.
     */
    public function jalankan(KonteksPesanAi $konteks, ToolCall $call): ToolResult
    {
        $galatPenyedia = $konteks->galatPenyedia;
        $catatArgumen = $konteks->catatArgumen;
        $konteks->galatPenyedia = [];
        $konteks->catatArgumen = true;

        $tool = $this->resolveTool($konteks, $call);

        if ($tool instanceof ToolResult) {
            return $tool;
        }

        $siap = $this->siapkanArgumen($konteks, $tool, $call, ['galatPenyedia' => $galatPenyedia, 'catatArgumen' => $catatArgumen]);

        if ($siap instanceof ToolResult) {
            return $siap;
        }

        [$arguments, $galat, $stripped] = $siap;
        $result = $this->eksekusiTool($konteks, $tool, $arguments, $galat);

        return $this->pencatat->catatTool($konteks, $call->name, $result, ['argumen' => $catatArgumen ? $arguments : [], 'dibuang' => $stripped]);
    }

    /**
     * Tool yang boleh dijalankan untuk panggilan ini, atau hasil penolakan yang sudah dicatat:
     * nama tidak dikenal, di luar hak peran, tidak ditawarkan pada pesan ini (pemilihan tool
     * dinamis: hanya tool yang ditawarkan yang boleh dijalankan, skemanya dikenal model), atau
     * argumen bukan objek JSON.
     */
    private function resolveTool(KonteksPesanAi $konteks, ToolCall $call): AiTool|ToolResult
    {
        $user = $konteks->user;
        $nama = $call->name;

        try {
            $tool = $this->registry->resolveFor($user, $nama);
        } catch (ToolException $e) {
            Log::warning('ai.tool_ditolak', ['user_id' => $user->getKey(), 'alasan' => $e->reason, 'tool' => mb_substr($nama, 0, 64)]);

            return $this->pencatat->catatTool($konteks, $nama, $e->reason === ToolException::UNKNOWN
                ? ToolResult::invalid('Tool tidak dikenal.')
                : ToolResult::denied($this->pesanTanpaHak($nama)), ['argumen' => []]);
        }

        if (! isset($konteks->tools[$tool->name()])) {
            return $this->pencatat->catatTool($konteks, $nama, ToolResult::invalid('Tool tidak ditawarkan untuk pesan ini. Minta pengguna menyebut modulnya dengan jelas.'), ['argumen' => []]);
        }

        if (! $call->argumentsValid) {
            return $this->pencatat->catatTool($konteks, $nama, ToolResult::invalid('Argumen harus berupa objek JSON.'), ['argumen' => []]);
        }

        return $tool;
    }

    /**
     * Argumen bersih siap eksekusi beserta galat kolom dan argumen terlindungi yang dibuang,
     * atau hasil penolakan (argumen terlalu panjang / tidak valid untuk tool baca).
     *
     * @param  array{galatPenyedia: array<string, list<string>>, catatArgumen: bool}  $opsi  galat kolom
     *                                                                                       dari penolakan penyedia dan apakah argumen boleh masuk jejak log
     * @return ToolResult|array{0: array<string, mixed>, 1: array<string, list<string>>, 2: list<string>}
     */
    private function siapkanArgumen(KonteksPesanAi $konteks, AiTool $tool, ToolCall $call, array $opsi): ToolResult|array
    {
        $galatPenyedia = $opsi['galatPenyedia'];
        // Argumen terlindungi dibuang; hanya tool yang menyatakannya eksplisit
        // (MenerimaArgumenTerlindungi) yang mempertahankan role/unit/sppg_id tingkat atas
        // (divalidasi enum + Form Request + Policy).
        [$arguments, $stripped] = PenyaringArgumenTerlindungi::stripProtectedFor($tool, $call->arguments);

        $json = (string) json_encode($arguments, JSON_UNESCAPED_UNICODE | JSON_PARTIAL_OUTPUT_ON_ERROR);

        if (mb_strlen($json) > (int) config('ai.agent.max_argument_chars', 4000)) {
            return $this->pencatat->catatTool($konteks, $call->name, ToolResult::invalid('Argumen terlalu panjang.'), ['argumen' => [], 'dibuang' => $stripped]);
        }

        $errors = $this->validator->validate($tool->parameters(), $arguments);
        $galat = $tool instanceof WriteDraftTool ? $galatPenyedia : [];

        if ($errors === []) {
            return [$arguments, $galat, $stripped];
        }

        // Tool tulis: kolom yang tidak lolos skema dibuang + dicatat sebagai galat kolom (draf
        // "perlu diperbaiki"), bukan dikembalikan ke LLM untuk ditanyakan balik. Tool baca /
        // galat tak terpetakan: ditolak seperti biasa.
        $pisah = $tool instanceof WriteDraftTool ? PemisahArgumen::pisahkan($this->validator, $tool->parameters(), $arguments) : null;

        if ($pisah === null) {
            return $this->pencatat->catatTool($konteks, $call->name, ToolResult::invalid('Argumen tidak valid: '.implode(' ', array_slice($errors, 0, 8))), ['argumen' => $opsi['catatArgumen'] ? $arguments : [], 'dibuang' => $stripped]);
        }

        [$arguments, $galatSkema] = $pisah;
        $konteks->catat('galat_skema', (int) $konteks->nilaiLog('galat_skema', 0) + 1);

        return [$arguments, GalatDraf::gabung($galatSkema, $galat), $stripped];
    }

    /**
     * Eksekusi tool dengan galat kolom server bila ada; penolakan hak, batas draf, dan galat
     * tak terduga menjadi hasil tool yang aman untuk model.
     *
     * @param  array<string, mixed>  $arguments
     * @param  array<string, list<string>>  $galat
     */
    private function eksekusiTool(KonteksPesanAi $konteks, AiTool $tool, array $arguments, array $galat): ToolResult
    {
        $context = $konteks->context;

        try {
            return $tool->execute($konteks->user, $arguments, $galat === [] ? $context : $context->denganGalatArgumen($galat));
        } catch (AuthorizationException) {
            return ToolResult::denied();
        } catch (DraftLimitException $e) {
            return ToolResult::denied($e->getMessage());
        } catch (Throwable $e) {
            report($e);

            return ToolResult::failed();
        }
    }

    /**
     * Pesan ke model untuk tool yang dikenal tetapi di luar hak peran: menyebut peran yang
     * BERHAK menurut matriks (bukan "Kepala SPPG/Admin"), agar penolakan model ke pengguna
     * akurat (P10). Nama tool sudah lolos NAME_PATTERN.
     */
    private function pesanTanpaHak(string $nama): string
    {
        $tool = $this->registry->all()[$nama] ?? null;
        $peran = $tool === null ? [] : HakModulAi::peranBerhak($tool->module(), $tool->action());

        return ToolResult::denied()->message.($peran === [] ? '' : ' Peran yang berhak: '.implode(', ', $peran).'.');
    }

    /** Tool call ke-$urutan pada satu langkah: dijalankan bila dalam batas, selain itu ditolak tercatat. */
    public function jalankanLangkah(KonteksPesanAi $konteks, ToolCall $call, int $urutan): ToolResult
    {
        return $urutan < $konteks->maxCalls
            ? $this->jalankan($konteks, $call)
            : $this->pencatat->catatTool($konteks, $call->name, ToolResult::denied('Terlalu banyak pemanggilan tool dalam satu langkah.'), ['argumen' => []]);
    }

    /**
     * Argumen yang ditolak penyedia dijalankan lewat pipeline tool biasa sebagai panggilan
     * sintetis; argumennya tidak dicatat (konteks sudah melarang pencatatan).
     *
     * @param  array<string, mixed>  $argumen
     */
    public function jalankanPenolakan(KonteksPesanAi $konteks, WriteDraftTool $tool, array $argumen): ToolResult
    {
        return $this->jalankan($konteks, new ToolCall('gagal_penyedia', $tool->name(), $argumen));
    }
}
