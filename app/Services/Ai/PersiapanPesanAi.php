<?php

namespace App\Services\Ai;

use App\Enums\JenisInputAi;
use App\Models\PembelianBahan;
use App\Services\Ai\Foto\NotaPembelian;
use App\Services\Ai\Llm\LlmClient;
use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ToolContext;
use App\Services\Ai\Tools\ToolRegistry;
use App\Services\Ai\Tools\ToolSelection;
use App\Services\Ai\Tools\ToolSelector;

/**
 * Persiapan satu pesan Agen AI sebelum loop tool-calling: hasil baca foto, penyaringan tool
 * per peran dan pemilihan subset sesuai niat, prompt sistem, pesan pengguna terbungkus data,
 * dan batas iterasi/panggilan/hasil untuk pesan ini.
 */
final class PersiapanPesanAi
{
    private readonly ToolRegistry $registry;

    private readonly ToolSelector $selector;

    private readonly HakModulAi $hak;

    private readonly IntentParser $parser;

    private readonly PembacaFotoAi $pembaca;

    public function __construct(ToolRegistry $registry, ToolSelector $selector, HakModulAi $hak, IntentParser $parser, PembacaFotoAi $pembaca)
    {
        $this->registry = $registry;
        $this->selector = $selector;
        $this->hak = $hak;
        $this->parser = $parser;
        $this->pembaca = $pembaca;
    }

    /**
     * Siapkan konteks pesan. Mengembalikan teks penolakan server bila pesan teks/suara jelas
     * menyasar modul tanpa hak peran (tanpa memanggil LLM); null bila loop boleh berjalan.
     */
    public function siapkan(KonteksPesanAi $konteks): ?string
    {
        ['user' => $user, 'input' => $input, 'text' => $text, 'jenis' => $jenis] = $konteks->bahanPilihPrompt();
        $konteks->mulaiPersiapan($this->parser->nonce());
        $bacaNota = $this->bolehBacaNota($konteks);
        $imageText = $this->bacaFoto($konteks, $bacaNota);
        $foto = $input->type === JenisInputAi::Foto && ($input->images !== [] || $imageText !== null);
        $gabungan = $konteks->terapkanHasilFoto($imageText, $foto);

        // Subset tool milik peran yang relevan (selalu subset forUser()).
        $allowed = $this->registry->forUser($user);

        // Pesan teks/suara yang jelas menyasar modul tanpa hak peran (Tabel 5): balasan SERVER
        // yang menyebut peran berhak, tanpa memanggil LLM (P10/P11). Tidak pernah membuka hak;
        // pesan ambigu tetap ke agen.
        if (! $foto && ($tolak = $this->hak->penolakan($user, $text, $jenis, $allowed)) !== null) {
            return $tolak;
        }

        $nota = $foto && $imageText !== null ? NotaPembelian::argumen($user, $imageText, $bacaNota) : null;

        if ($nota === false) {
            // Jalur cadangan dan pemulihan galat penyedia juga hanya boleh menjalankan tool yang ditawarkan.
            $allowed = array_filter($allowed, fn (AiTool $tool) => $tool->module() !== 'pembelian-bahan' || ! $tool->isWrite());
            $nota = null;
        }

        $konteks->nota = $nota;
        $this->siapkanPrompt($konteks, $this->pilihTool($konteks, $allowed));

        return null;
    }

    /**
     * Hasil baca foto tahap vision, atau hasil percobaan sebelumnya pada proses ulang
     * (retry 429: model vision tidak dipanggil dua kali).
     */
    private function bacaFoto(KonteksPesanAi $konteks, bool $bacaNota): ?string
    {
        ['sebelumnya' => $sebelumnya, 'bisa' => $bisa] = $konteks->bahanBacaFoto();

        return $sebelumnya ?? ($bisa ? $this->pembaca->baca($konteks, $bacaNota) : null);
    }

    /**
     * Pemilihan tool dinamis sesuai niat pesan; foto memakai subset dokumen.
     *
     * @param  array<string, AiTool>  $allowed
     */
    private function pilihTool(KonteksPesanAi $konteks, array $allowed): ToolSelection
    {
        ['foto' => $foto, 'text' => $text, 'gabungan' => $gabungan, 'jenis' => $jenis, 'notaKosong' => $notaKosong]
            = $konteks->bahanPilihPrompt();

        return $foto
            ? $this->selector->selectFoto($allowed, $text, $notaKosong ? $gabungan : 'pembelian bahan dari pemasok')
            : $this->selector->select($allowed, $gabungan, $jenis);
    }

    /** Prompt sistem, pesan pengguna, konteks tool, dan batas loop untuk pesan ini. */
    private function siapkanPrompt(KonteksPesanAi $konteks, ToolSelection $selection): void
    {
        ['user' => $user, 'foto' => $foto, 'text' => $text, 'nonce' => $nonce, 'gabungan' => $gabungan, 'jenis' => $jenis]
            = $konteks->bahanPilihPrompt();
        $tools = $selection->tools;
        $prompt = KonteksPrompt::buat(array_keys($tools), $nonce);
        $prompt->denganModulLain($selection->active ? $selection->otherModules : []);
        $prompt->denganFoto($foto);
        $prompt->denganHakTerkait($foto ? [] : $this->hak->catatanPrompt($user, $text, $jenis));
        $konteks->terapkanPrompt([
            'tools' => $tools,
            'schemas' => $selection->schemas,
            'aktif' => $selection->active,
            'system' => $this->parser->systemPrompt($user, $prompt),
            'messages' => [$this->parser->userMessage($konteks)],
            // Teks pengguna hanya untuk penjagaan server (ResolverReferensi), tidak disimpan dan tidak dikirim ulang.
            'context' => new ToolContext($konteks->idInteraksi(), $jenis, $gabungan),
            'maksIterasi' => max(1, (int) ($foto ? config('ai.foto.max_iterations', 3) : config('ai.agent.max_iterations', 4))),
            'maksPanggilan' => max(1, (int) config('ai.agent.max_tool_calls_per_turn', 5)),
            'maksHasil' => (int) ($foto ? config('ai.foto.max_tool_result_chars', 1500) : config('ai.agent.max_tool_result_chars', 6000)),
        ]);
    }

    private function bolehBacaNota(KonteksPesanAi $konteks): bool
    {
        ['user' => $user, 'text' => $text, 'jenis' => $jenis] = $konteks->bahanPilihPrompt();

        return $jenis === JenisInputAi::Foto
            && $user->can('create', PembelianBahan::class)
            && in_array(NotaPembelian::TOOL, (array) config('ai.foto.tool_tulis'), true)
            && NotaPembelian::sesuaiKeterangan($text);
    }

    /** Pelindung token foto sebelum unduhan (lihat PembacaFotoAi::cekAnggaranGambar). */
    public function cekAnggaranGambar(LlmClient $llm): void
    {
        $this->pembaca->cekAnggaranGambar($llm);
    }
}
