<?php

namespace App\Services\Ai;

use App\Enums\HasilAi;
use App\Enums\JenisInputAi;
use App\Models\AiDraft;
use App\Models\AiInteraction;
use App\Models\User;
use App\Services\Ai\Llm\LlmClient;
use App\Services\Ai\Llm\SupportsVision;
use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ToolContext;

/**
 * Keadaan satu pesan Agen AI selama diproses AiAgentService dan kolaboratornya: pengguna,
 * masukan, interaksi yang dicatat, jejak log angka, pilihan tool, riwayat pesan model, dan
 * draf yang terbentuk. Satu konteks hanya untuk satu percobaan pemrosesan pesan.
 */
final class KonteksPesanAi
{
    /** Klien LLM percobaan ini (dapat diganti perekam pada evaluasi). */
    public LlmClient $llm;

    public float $started;

    public ?AiInteraction $interaction = null;

    /** Teks masukan yang sudah dibersihkan IntentParser. */
    public string $text = '';

    /** @var array<string, mixed> jejak angka pesan (tanpa isi pesan) untuk ai_interactions */
    public array $log = [];

    /** Hasil baca foto percobaan ini, untuk dipakai ulang bila pesan ditunda. Tidak di-log. */
    public ?string $teksVision = null;

    public float $deadline = 0.0;

    public string $nonce = '';

    public ?HasilBahanAi $bahan = null;

    public ?string $imageText = null;

    public bool $foto = false;

    /** Pesan foto tanpa retry HTTP penyedia agar kuota token tidak habis. */
    public bool $tanpaUlang = false;

    /** @var array<string, AiTool> tool yang ditawarkan pada pesan ini */
    public array $tools = [];

    /** @var list<array<string, mixed>> skema tool yang ditawarkan */
    public array $schemas = [];

    public string $system = '';

    /** @var list<array<string, mixed>> riwayat pesan untuk model */
    public array $messages = [];

    public ?ToolContext $context = null;

    /** Teks gabungan keterangan dan hasil baca foto untuk pemilihan tool dan penjagaan server. */
    public string $gabungan = '';

    /** @var array<string, mixed>|null argumen nota pembelian yang dicocokkan server */
    public ?array $nota = null;

    public int $maxIterations = 1;

    public int $maxCalls = 1;

    public int $maxHasil = 0;

    /** @var list<AiDraft> draf yang terbentuk pada giliran ini */
    public array $drafts = [];

    public ?string $final = null;

    public string $model = '';

    /** Model panggilan yang sedang dicatat tokennya (teks atau vision). */
    public string $modelAktif = '';

    public bool $sudahUlang = false;

    public bool $dikoreksi = false;

    /** @var array<string, list<string>> galat kolom dari penolakan penyedia untuk panggilan tool berikut */
    public array $galatPenyedia = [];

    /** False bila argumen tool berikut tidak boleh masuk jejak log. */
    public bool $catatArgumen = true;

    public function __construct(
        public readonly User $user,
        public readonly AiInput $input,
        public readonly PercobaanAi $percobaan,
    ) {
        $this->started = microtime(true);
        $this->log = ['iterasi' => 0, 'tools' => [], 'panjang_masukan' => 0, 'gambar' => count($input->images)];
    }

    /** Catat satu nilai jejak log pesan. */
    public function catat(string $kunci, mixed $nilai): void
    {
        $this->log[$kunci] = $nilai;
    }

    /** Nilai jejak log pesan, atau nilai bawaan bila belum dicatat. */
    public function nilaiLog(string $kunci, mixed $bawaan = null): mixed
    {
        return $this->log[$kunci] ?? $bawaan;
    }

    public function idInteraksi(): ?int
    {
        return $this->interaction?->id;
    }

    /**
     * Interaksi pesan ini: proses ulang (retry 429) memakai ulang interaksi percobaan
     * sebelumnya agar tidak digandakan, selain itu interaksi baru dibuat.
     */
    public function siapkanInteraksi(string $model): void
    {
        $user = $this->user;
        $percobaan = $this->percobaan;
        // Batas laju dan pelindung token berlaku seperti permintaan baru pada proses ulang.
        $interaction = null;

        if ($percobaan->interaksiId !== null) {
            $query = AiInteraction::query()->withoutGlobalScopes();
            $query->whereKey($percobaan->interaksiId);
            $interaction = $query->where('user_id', $user->getKey())->first();
        }

        $sebelumnya = $interaction === null ? [] : (array) ($interaction->argumen ?? []);
        $this->interaction = $interaction ?? AiInteraction::query()->create([
            'sppg_id' => $user->isInvestor() ? $user->sppgAktifId() : $user->sppg_id,
            'user_id' => $user->getKey(),
            'jenis_input' => $this->input->type,
            'model' => mb_substr($model, 0, 100),
            'hasil' => HasilAi::Gagal,
        ]);
        $this->logAwal($interaction !== null, $sebelumnya);
    }

    /**
     * Jejak log awal: nomor percobaan, pemakaian ulang hasil baca foto (token vision
     * percobaan pertama tetap tercatat, angka saja), dan durasi suara.
     *
     * @param  array<string, mixed>  $sebelumnya
     */
    private function logAwal(bool $lanjutan, array $sebelumnya): void
    {
        $percobaan = $this->percobaan;

        if ($percobaan->ulang()) {
            $this->catat('percobaan', $percobaan->ke);
        }

        if ($lanjutan && $percobaan->teksVision !== null) {
            $this->catat('gambar', max(1, (int) ($sebelumnya['gambar'] ?? 1)));
            $this->catat('media_terkirim', true);
            $this->catat('vision', 'dipakai_ulang');
            if (isset($sebelumnya['token_vision'])) {
                $this->catat('token_vision', $sebelumnya['token_vision']);
            }
        }

        if ($this->input->detikAudio > 0) {
            $this->catat('stt_detik', $this->input->detikAudio);
        }
    }

    /** @return array{input: AiInput, text: string, nonce: string, imageText: ?string} bahan pesan pengguna terbungkus data */
    public function bahanPesanPengguna(): array
    {
        return ['input' => $this->input, 'text' => $this->text, 'nonce' => $this->nonce, 'imageText' => $this->imageText];
    }

    /** Teks masukan bersih tercatat; true bila pesan kosong (tanpa teks, gambar, dan hasil baca foto). */
    public function terapkanTeksBersih(string $text): bool
    {
        $this->text = $text;
        $this->catat('panjang_masukan', mb_strlen($text));

        return $text === '' && $this->input->images === [] && $this->percobaan->teksVision === null;
    }

    /** Awal persiapan pesan: batas waktu loop, penanda blok data, dan pelacak bahan. */
    public function mulaiPersiapan(string $nonce): void
    {
        $this->deadline = $this->started + (float) config('ai.agent.time_budget_seconds', 25);
        $this->nonce = $nonce;
        $this->bahan = new HasilBahanAi($this->text);
    }

    /** Hasil baca foto tercatat; mengembalikan teks gabungan keterangan dan hasil baca. */
    public function terapkanHasilFoto(?string $imageText, bool $foto): string
    {
        $this->imageText = $imageText;
        $this->teksVision = $imageText;
        $this->foto = $foto;
        // Pesan foto: tanpa retry HTTP (429/5xx) agar kuota TPM tidak habis; satu-satunya ulang = tool_use_failed.
        $this->tanpaUlang = $foto;
        $this->gabungan = trim($this->text.' '.($imageText ?? ''));

        return $this->gabungan;
    }

    /** @return array{sebelumnya: ?string, bisa: bool} hasil vision percobaan sebelumnya dan kemampuan baca foto */
    public function bahanBacaFoto(): array
    {
        return [
            'sebelumnya' => $this->percobaan->teksVision,
            'bisa' => $this->input->images !== [] && $this->llm instanceof SupportsVision,
        ];
    }

    /**
     * @return array{user: User, input: AiInput, foto: bool, text: string, nonce: string, gabungan: string,
     *               jenis: JenisInputAi, notaKosong: bool} bahan pemilihan tool dan prompt
     */
    public function bahanPilihPrompt(): array
    {
        return [
            'user' => $this->user,
            'input' => $this->input,
            'foto' => $this->foto,
            'text' => $this->text,
            'nonce' => $this->nonce,
            'gabungan' => $this->gabungan,
            'jenis' => $this->input->type,
            'notaKosong' => $this->nota === null,
        ];
    }

    /**
     * Tool terpilih, prompt, riwayat awal, konteks tool, dan batas loop tercatat.
     *
     * @param  array{tools: array<string, AiTool>, schemas: list<array<string, mixed>>, aktif: bool, system: string,
     *               messages: list<array<string, mixed>>, context: ToolContext, maksIterasi: int, maksPanggilan: int,
     *               maksHasil: int}  $isi
     */
    public function terapkanPrompt(array $isi): void
    {
        ['tools' => $this->tools, 'schemas' => $this->schemas, 'system' => $this->system,
            'messages' => $this->messages, 'context' => $this->context, 'maksIterasi' => $this->maxIterations,
            'maksPanggilan' => $this->maxCalls, 'maksHasil' => $this->maxHasil] = $isi;
        $this->catat('tool_ditawarkan', count($this->tools));

        if ($isi['aktif']) {
            $this->catat('tool_dipilih', true);
        }

        $this->model = $this->llm->modelName();
    }

    /** Mulai iterasi loop ke-$iterasi; false bila batas iterasi atau waktu habis. */
    public function mulaiIterasi(int $iterasi): bool
    {
        if ($iterasi >= $this->maxIterations || microtime(true) > $this->deadline) {
            return false;
        }

        $this->catat('iterasi', $iterasi + 1);

        return true;
    }

    /** @return array{foto: bool, adaDraf: bool} keadaan draf untuk keputusan berhenti loop */
    public function keadaanDraf(): array
    {
        return ['foto' => $this->foto, 'adaDraf' => $this->drafts !== []];
    }

    /** @param array<string, mixed> $pesan satu pesan riwayat untuk model */
    public function tambahPesan(array $pesan): void
    {
        $this->messages[] = $pesan;
    }

    /** Draf dari hasil tool tercatat beserta jejak bahannya; mengembalikan drafnya bila ada. */
    public function terimaHasilTool(mixed $call, mixed $result): ?AiDraft
    {
        if ($result->draft !== null) {
            $this->drafts[] = $result->draft;
        }

        $this->bahan->catat($call, $result);

        return $result->draft;
    }

    /** Tool yang ditawarkan pada pesan ini dengan nama itu, atau null. */
    public function toolDitawarkan(string $nama): mixed
    {
        return $this->tools[$nama] ?? null;
    }

    /**
     * Galat kolom penolakan penyedia untuk panggilan tool berikut, tanpa mencatat argumennya
     * (failed_generation tidak pernah masuk log).
     *
     * @param  array<string, list<string>>  $galat
     */
    public function siapkanDrafPenolakan(array $galat): void
    {
        $this->galatPenyedia = $galat;
        $this->catatArgumen = false;
    }

    /** Draf dari penolakan penyedia tercatat sebagai draf giliran ini. */
    public function terimaDrafPenolakan(AiDraft $draft): void
    {
        $this->catat('draf_dari_penolakan', 1);
        $this->drafts[] = $draft;
    }

    /** Argumen nota yang dicocokkan server bila tool-nya ditawarkan, selain itu null. */
    public function notaUntukTool(string $namaTool): ?array
    {
        return $this->nota !== null && isset($this->tools[$namaTool]) ? $this->nota : null;
    }

    /**
     * @return array{system: string, messages: list<array<string, mixed>>, schemas: list<array<string, mixed>>,
     *               model: string, deadline: float, tanpaUlang: bool, llm: LlmClient} bahan satu panggilan chat
     */
    public function bahanChat(?string $catatanUlang): array
    {
        $this->modelAktif = $this->model;

        return [
            'system' => $this->system.($catatanUlang === null ? '' : "\n\n".$catatanUlang),
            'messages' => $this->messages,
            'schemas' => $this->schemas,
            'model' => $this->model,
            'deadline' => $this->deadline,
            'tanpaUlang' => $this->tanpaUlang,
            'llm' => $this->llm,
        ];
    }

    /** Pemakaian token model teks pesan ini bertambah (usage nyata atau estimasi). */
    public function catatTokenPesan(int $token): void
    {
        $this->catat('token_pesan', (int) $this->nilaiLog('token_pesan', 0) + $token);
    }
}
