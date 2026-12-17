<?php

namespace App\Services\Ai;

use App\Enums\HasilAi;
use App\Services\Ai\Foto\NotaPembelian;
use App\Services\Ai\Llm\JalurSkema;
use App\Services\Ai\Llm\LlmClient;
use App\Services\Ai\Llm\LlmException;
use App\Services\Ai\Llm\LlmResponse;
use App\Services\Ai\Tools\PemisahArgumen;
use App\Services\Ai\Tools\WriteDraftTool;

/**
 * Loop tool-calling satu pesan Agen AI (maks iterasi config): panggil model, jalankan tool
 * call lewat PenjalanToolAi, berhenti begitu draf perlu diperbaiki atau draf foto terbentuk,
 * dan pulihkan galat penyedia dengan draf yang sudah ada.
 */
final class LoopAgentAi
{
    private readonly PersiapanPesanAi $persiapan;

    private readonly PemanggilLlmAi $pemanggil;

    private readonly PenjalanToolAi $penjalan;

    private readonly PenyusunBalasanAi $penyusun;

    public function __construct(PersiapanPesanAi $persiapan, PemanggilLlmAi $pemanggil, PenjalanToolAi $penjalan, PenyusunBalasanAi $penyusun)
    {
        $this->persiapan = $persiapan;
        $this->pemanggil = $pemanggil;
        $this->penjalan = $penjalan;
        $this->penyusun = $penyusun;
    }

    /** Jalankan loop untuk pesan yang sudah lolos pemeriksaan awal AiAgentService. */
    public function jalankan(KonteksPesanAi $konteks): AiReply
    {
        $tolak = $this->persiapan->siapkan($konteks);

        if ($tolak !== null) {
            return $this->penyusun->balasPenolakanHak($konteks, $tolak);
        }

        for ($i = 0; $konteks->mulaiIterasi($i); $i++) {

            try {
                $response = $this->panggilModel($konteks, $i);
            } catch (LlmException $e) {
                return $this->pulihkanGalat($konteks, $e);
            }

            if (! $response->hasToolCalls()) {
                if ($this->koreksiTeksTool($konteks, $response, $i)) {
                    continue;
                }

                $konteks->final = $response->text;
                break;
            }

            $balasan = $this->langkahTool($konteks, $response);

            if ($balasan !== null) {
                return $balasan;
            }

            // Foto: draf sudah terbentuk -> BERHENTI tanpa iterasi ringkasan LLM (iterasi itu
            // yang memicu 429 TPM di staging). Balasan disusun server; layar
            // konfirmasi/tombol Mini App per draf dari AiChatHandler.
            ['foto' => $foto, 'adaDraf' => $adaDraf] = $konteks->keadaanDraf();

            if ($foto && $adaDraf) {
                return $this->penyusun->balasDrafFoto($konteks);
            }
        }

        return $this->penyusun->akhiri($konteks);
    }

    /**
     * Respons model untuk iterasi ini. Nota lengkap memakai rujukan yang sudah dicocokkan
     * server sebagai tool call pertama, tetap melalui penjalanan tool dan validasi draf.
     *
     * @throws LlmException
     */
    private function panggilModel(KonteksPesanAi $konteks, int $iterasi): LlmResponse
    {
        $nota = $iterasi === 0 ? $konteks->notaUntukTool(NotaPembelian::TOOL) : null;

        return $nota !== null
            ? LlmResponse::toolCall(NotaPembelian::TOOL, $nota)
            : $this->pemanggil->chat($konteks);
    }

    /**
     * Model meniru panggilan/hasil tool sebagai TEKS atau mengklaim draf tanpa memanggil tool
     * tulis: SATU iterasi koreksi dengan catatan sistem. Teks itu tidak dikirim ke pengguna
     * dan tidak dikirim balik ke penyedia (riwayat pesan tidak diubah).
     */
    private function koreksiTeksTool(KonteksPesanAi $konteks, LlmResponse $response, int $iterasi): bool
    {
        if ($konteks->dikoreksi || $konteks->drafts !== [] || $iterasi + 1 >= $konteks->maxIterations
            || ! $this->penyusun->perluKoreksi($konteks, $response->text)) {
            return false;
        }

        $konteks->dikoreksi = true;
        $konteks->catat('koreksi_tool_teks', 1);
        $konteks->system .= "\n\n".$this->penyusun->catatanKoreksi($konteks);

        return true;
    }

    /**
     * Jalankan semua tool call satu langkah model dan tambahkan hasilnya ke riwayat pesan.
     * Balasan non-null berarti loop berhenti di sini (draf perlu diperbaiki).
     */
    private function langkahTool(KonteksPesanAi $konteks, LlmResponse $response): ?AiReply
    {
        $konteks->tambahPesan([
            'role' => 'assistant',
            'content' => $response->text,
            'tool_calls' => array_map(fn ($panggilan) => $panggilan->toArray(), $response->toolCalls),
        ]);

        foreach ($response->toolCalls as $n => $call) {
            $result = $this->penjalan->jalankanLangkah($konteks, $call, $n);
            $draft = $konteks->terimaHasilTool($call, $result);

            // Masukan salah: BERHENTI di sini (tanpa panggilan LLM lagi, tanpa pertanyaan
            // balik). Balasan disusun server; draf dibuka di Mini App untuk diperbaiki. Sisa
            // tool call pada langkah ini tidak dijalankan.
            if ($result->perluDiperbaiki()) {
                $tertunda = count($response->toolCalls) - $n - 1;

                if ($tertunda > 0) {
                    $konteks->catat('aksi_tertunda', $tertunda);
                }

                return $this->penyusun->balasPerbaikan($konteks, $draft, $tertunda > 0);
            }

            $konteks->tambahPesan([
                'role' => 'tool',
                'tool_call_id' => $call->id,
                'name' => $call->name,
                'content' => $this->penyusun->bungkusHasilTool($konteks, $result),
                'is_error' => $result->isError(),
            ]);
        }

        return null;
    }

    /**
     * Galat penyedia di tengah loop: draf perlu diperbaiki dari penolakan tool bila bisa,
     * draf yang sudah terbentuk tetap ditawarkan, selain itu galat dilempar ke AiAgentService.
     *
     * @throws LlmException
     */
    private function pulihkanGalat(KonteksPesanAi $konteks, LlmException $e): AiReply
    {
        // tool_use_failed yang tetap gagal setelah SATU percobaan ulang (atau tanpa waktu untuk
        // ulang): bagian yang sudah dipahami menjadi draf "perlu diperbaiki" (tanpa panggilan
        // LLM lagi).
        if ($e->toolGagal() && ($balasan = $this->drafDariPenolakan($konteks, $e)) !== null) {
            return $balasan;
        }

        ['adaDraf' => $adaDraf] = $konteks->keadaanDraf();

        if (! $adaDraf) {
            throw $e;
        }

        // Draf dari langkah sebelumnya sudah tersimpan sebagai AiDraft: tetap ditawarkan
        // (tidak dibuat ulang).
        return $this->penyusun->balasDrafServer($konteks, [
            'hasil' => HasilAi::Fallback,
            'error' => $e->logLabel(),
            'penutup' => 'Sebagian permintaan sudah disiapkan sebagai draf. Periksa dan simpan di Mini App.',
        ]);
    }

    /**
     * tool_use_failed final (percobaan ulang SATU kali sudah habis/tidak sempat): argumen yang
     * ditolak penyedia (failed_generation, data tak tepercaya) dijalankan lewat pipeline tool
     * BIASA (tool dikenal + milik peran + ditawarkan, argumen terlindungi dibuang, skema ->
     * PemisahArgumen, Form Request) dengan kolom yang ditolak penyedia dikosongkan. Hasil draf
     * menjadi balasan server + tombol Mini App. Hanya tool tulis; argumen tidak dicatat di log
     * interaksi (failed_generation tidak pernah disimpan). Null = tidak berlaku (galat ramah
     * seperti biasa).
     */
    private function drafDariPenolakan(KonteksPesanAi $konteks, LlmException $e): ?AiReply
    {
        $tool = $e->tool === null ? null : $konteks->toolDitawarkan($e->tool);

        if (! $tool instanceof WriteDraftTool) {
            return null;
        }

        $konteks->siapkanDrafPenolakan(PemisahArgumen::dariJalurPenyedia(JalurSkema::saring($e->jalur, JalurSkema::namaProperti($tool->parameters()))));
        $result = $this->penjalan->jalankanPenolakan($konteks, $tool, $e->argumenGagal ?? []);

        if ($result->draft === null) {
            return null;
        }

        $konteks->terimaDrafPenolakan($result->draft);

        if ($result->perluDiperbaiki()) {
            return $this->penyusun->balasPerbaikan($konteks, $result->draft);
        }

        return $this->penyusun->balasDrafServer($konteks, [
            'hasil' => HasilAi::Sukses,
            'error' => null,
            'penutup' => 'Draf sudah disiapkan. Periksa dan simpan di Mini App. Data BELUM disimpan.',
        ]);
    }

    /** Pelindung token foto sebelum unduhan (lihat PembacaFotoAi::cekAnggaranGambar). */
    public function cekAnggaranGambar(LlmClient $llm): void
    {
        $this->persiapan->cekAnggaranGambar($llm);
    }
}
