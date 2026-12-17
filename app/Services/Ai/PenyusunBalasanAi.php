<?php

namespace App\Services\Ai;

use App\Enums\HasilAi;
use App\Models\AiDraft;
use App\Services\Ai\Catalog\DraftToolResolver;
use App\Services\Ai\Drafts\GalatDraf;
use App\Services\Ai\Tools\AiTool;
use App\Services\Ai\Tools\ToolResult;
use App\Services\Ai\Tools\WriteDraftTool;
use Throwable;

/**
 * Penyusunan balasan akhir satu pesan Agen AI: ringkasan draf dari server, balasan perbaikan
 * masukan salah, penyaringan jawaban teks model, dan catatan koreksi bila model meniru
 * panggilan tool sebagai teks.
 */
final class PenyusunBalasanAi
{
    /** Jumlah kalimat ringkasan draf maksimum di balasan (sama dengan batas tombol draf AiChatHandler). */
    private const MAKS_RINGKASAN_DRAF = 3;

    private readonly DraftToolResolver $resolver;

    private readonly PencatatPesanAi $pencatat;

    private readonly IntentParser $parser;

    public function __construct(DraftToolResolver $resolver, PencatatPesanAi $pencatat, IntentParser $parser)
    {
        $this->resolver = $resolver;
        $this->pencatat = $pencatat;
        $this->parser = $parser;
    }

    /** Balasan penolakan modul tanpa hak peran, disusun server tanpa memanggil LLM. */
    public function balasPenolakanHak(KonteksPesanAi $konteks, string $tolak): AiReply
    {
        $konteks->catat('tolak_hak_modul', 1);
        $konteks->catat('balasan', 'server');

        return $this->pencatat->finish($konteks, HasilAi::Ditolak, 'tanpa_hak_modul', new AiReply(
            $tolak,
            interactionId: $konteks->idInteraksi(),
        ));
    }

    /** Balasan setelah draf dari foto terbentuk (loop berhenti tanpa iterasi ringkasan LLM). */
    public function balasDrafFoto(KonteksPesanAi $konteks): AiReply
    {
        $konteks->catat('berhenti_setelah_draf', 1);

        return $this->pencatat->finish($konteks, HasilAi::Sukses, null, new AiReply(
            $this->teksDraf($konteks, AiAgentService::PESAN_DRAF_FOTO),
            $konteks->drafts,
            interactionId: $konteks->idInteraksi(),
        ));
    }

    /**
     * Balasan jalur kesalahan masukan: SATU pesan server (label modul + daftar kolom, tanpa
     * nilai masukan) dan draf "perlu diperbaiki" di urutan pertama (tombol Mini App di
     * AiChatHandler). Ada aksi lain pada pesan yang sama yang tidak diproses karena loop
     * berhenti disebut perlu dikirim ulang.
     */
    public function balasPerbaikan(KonteksPesanAi $konteks, AiDraft $draft, bool $adaTertunda = false): AiReply
    {
        $konteks->catat('perlu_diperbaiki', 1);
        $label = (string) config("rbac.modules.{$draft->module}.label", $draft->module);
        $lain = array_values(array_filter($konteks->drafts, fn (AiDraft $kandidat) => $kandidat->getKey() !== $draft->getKey()));
        $teks = GalatDraf::pesanBalasan($label, GalatDraf::dari($draft));

        if ($adaTertunda) {
            $teks .= ' '.GalatDraf::PESAN_TERTUNDA;
        }

        return $this->pencatat->finish($konteks, HasilAi::Sukses, null, new AiReply(
            $teks,
            [$draft, ...$lain],
            interactionId: $konteks->idInteraksi(),
        ));
    }

    /** Akhiri percakapan setelah loop tool-calling selesai atau terpotong. */
    public function akhiri(KonteksPesanAi $konteks): AiReply
    {
        $statuses = array_column($konteks->log['tools'], 'status');
        $deniedOnly = $statuses !== [] && array_diff($statuses, [ToolResult::DITOLAK, ToolResult::INVALID]) === [];
        $drafts = $konteks->drafts;

        if ($konteks->final === null && ($konteks->foto || ! $konteks->bahan->sudahDicari() || $drafts !== [])) {
            // Loop terpotong (iterasi/waktu habis): jangan teruskan; draf yang sudah ada tetap ditawarkan.
            return $this->pencatat->finish($konteks, HasilAi::Fallback, 'loop_terpotong', new AiReply(
                $drafts === []
                    ? 'Maaf, permintaan ini belum dapat diselesaikan otomatis. Silakan isi lewat formulir di Mini App.'
                    : $this->teksDraf($konteks, 'Sebagian permintaan sudah disiapkan sebagai draf. Periksa dan simpan di Mini App.'),
                $drafts,
                fallback: $drafts === [],
                interactionId: $konteks->idInteraksi(),
            ));
        }

        // Draf terbentuk pada giliran ini: balasan = ringkasan yang dirender SERVER dari data
        // draf (tanpa id internal dan skor keyakinan), BUKAN teks model. Layar
        // konfirmasi/tombol per draf dikirim AiChatHandler.
        if ($drafts !== []) {
            $konteks->catat('balasan', 'server');

            return $this->pencatat->finish($konteks, $deniedOnly ? HasilAi::Ditolak : HasilAi::Sukses, null, new AiReply(
                $this->teksDraf($konteks, AiAgentService::PESAN_DRAF),
                $drafts,
                interactionId: $konteks->idInteraksi(),
            ));
        }

        return $this->balasanTanpaDraf($konteks, $deniedOnly);
    }

    /**
     * Tanpa draf: jawaban model disaring (tag hasil_tool, JSON hasil tool). Sisa jejak internal
     * (fail-safe) atau klaim "draf disiapkan/data tersimpan" padahal tidak ada AiDraft baru
     * menjadi pesan server yang jujur + tombol Mini App.
     */
    private function balasanTanpaDraf(KonteksPesanAi $konteks, bool $deniedOnly): AiReply
    {
        [$bersih, $dibuang] = PenyaringBalasan::saring($konteks->final ?? '');

        if ($dibuang > 0) {
            $konteks->catat('balasan_disaring', $dibuang);
        }

        $reply = $bersih === null ? '' : $this->cleanOutput($bersih);
        $alasan = $this->alasanTanpaDraf($bersih, $reply, $dibuang);

        if ($alasan !== null) {
            $konteks->catat('balasan', 'server');

            return $this->pencatat->finish($konteks, HasilAi::Fallback, $alasan, new AiReply(
                AiAgentService::PESAN_TANPA_DRAF,
                fallback: true,
                interactionId: $konteks->idInteraksi(),
            ));
        }

        $ringkasanBahan = $konteks->bahan->lengkapi($reply);
        if ($ringkasanBahan !== null) {
            $konteks->catat('balasan', 'server');
            $reply = $this->cleanOutput($ringkasanBahan);
        }

        return $this->pencatat->finish($konteks, $deniedOnly ? HasilAi::Ditolak : HasilAi::Sukses, null, new AiReply(
            $reply === '' ? 'Baik.' : $reply,
            interactionId: $konteks->idInteraksi(),
        ));
    }

    /** Alasan jawaban model diganti pesan jujur server, atau null bila jawaban boleh diteruskan. */
    private function alasanTanpaDraf(?string $bersih, string $reply, int $dibuang): ?string
    {
        return match (true) {
            $bersih === null || PenyaringBalasan::adaJejakInternal($reply) => 'tanpa_draf:sisa_jejak',
            PenyaringBalasan::klaimDraf($reply) => 'tanpa_draf:klaim_draf',
            $reply === '' && $dibuang > 0 => 'tanpa_draf:jejak_dibuang',
            default => null,
        };
    }

    /**
     * Ringkasan draf yang dirender SERVER dari draf tersimpan: satu kalimat per draf
     * (WriteDraftTool::kalimatDraf: nama dari basis data, tanpa id internal/skor keyakinan) +
     * kalimat penutup. Dipanggil di dalam ActingUser::run. Galat menyusun ringkasan tidak
     * menggagalkan balasan (label modul saja).
     */
    public function teksDraf(KonteksPesanAi $konteks, string $penutup): string
    {
        $drafts = $konteks->drafts;
        $baris = [];

        foreach (array_slice($drafts, 0, self::MAKS_RINGKASAN_DRAF) as $draft) {
            $kalimat = null;

            try {
                $kalimat = $this->resolver->resolve($draft)?->kalimatDraf($konteks->user, $draft);
            } catch (Throwable $e) {
                report($e);
            }

            $kalimat = is_string($kalimat) ? WriteDraftTool::satuBaris($kalimat, 300) : '';
            $baris[] = $kalimat !== '' && ! PenyaringBalasan::adaJejakInternal($kalimat)
                ? $kalimat
                : 'Draf '.WriteDraftTool::satuBaris((string) config("rbac.modules.{$draft->module}.label", $draft->module), 60);
        }

        if (count($drafts) > self::MAKS_RINGKASAN_DRAF) {
            $baris[] = 'Dan '.(count($drafts) - self::MAKS_RINGKASAN_DRAF).' draf lain (lihat di Mini App).';
        }

        return implode("\n", [...$baris, $penutup]);
    }

    /**
     * Jawaban teks (tanpa tool call) perlu satu iterasi koreksi: fitur aktif, ada tool tulis
     * yang ditawarkan, sisa waktu cukup, dan teks meniru panggilan/hasil tool (jejak internal)
     * atau mengklaim draf tanpa draf.
     */
    public function perluKoreksi(KonteksPesanAi $konteks, string $text): bool
    {
        return (bool) config('ai.agent.koreksi_tool_teks', true)
            && $this->namaToolTulis($konteks->tools) !== []
            && $konteks->deadline - microtime(true) >= PemanggilLlmAi::MIN_SISA_ULANG
            && (PenyaringBalasan::adaJejakInternal($text) || PenyaringBalasan::klaimDraf($text));
    }

    /** Catatan koreksi tepercaya untuk iterasi tambahan setelah teks meniru panggilan tool. */
    public function catatanKoreksi(KonteksPesanAi $konteks): string
    {
        return $this->parser->catatanToolTeks($this->namaToolTulis($konteks->tools));
    }

    /** Hasil tool dibungkus sebagai DATA dengan penanda acak pesan ini untuk model. */
    public function bungkusHasilTool(KonteksPesanAi $konteks, ToolResult $result): string
    {
        return $this->parser->wrapToolResult($result->toModelContent($konteks->maxHasil), $konteks->nonce);
    }

    /**
     * @param  array<string, AiTool>  $tools
     * @return list<string>
     */
    private function namaToolTulis(array $tools): array
    {
        return array_values(array_map(fn (AiTool $tool) => $tool->name(), array_filter($tools, fn (AiTool $tool) => $tool instanceof WriteDraftTool)));
    }

    /** Teks polos aman: tanpa karakter kontrol dan penanda Markdown mentah, dipotong ke batas keluaran. */
    private function cleanOutput(string $text): string
    {
        $text = (string) preg_replace('/[\x00-\x08\x0B\x0C\x0E-\x1F\x7F]/u', '', $text);
        $text = trim(AiAgentService::tanpaMarkdown($text));
        $max = (int) config('ai.agent.max_output_chars', 3500);

        return mb_strlen($text) > $max ? rtrim(mb_substr($text, 0, $max - 1)).'…' : $text;
    }

    /**
     * Balasan server untuk draf yang sudah terbentuk (sebelum galat penyedia atau dari
     * argumen yang ditolak penyedia): ringkasan draf server dan penutupnya.
     *
     * @param  array{hasil: HasilAi, error: ?string, penutup: string}  $isi
     */
    public function balasDrafServer(KonteksPesanAi $konteks, array $isi): AiReply
    {
        ['hasil' => $hasil, 'error' => $error, 'penutup' => $penutup] = $isi;

        return $this->pencatat->finish($konteks, $hasil, $error, new AiReply(
            $this->teksDraf($konteks, $penutup),
            $konteks->drafts,
            interactionId: $konteks->idInteraksi(),
        ));
    }
}
