<?php

namespace App\Services\Ai\Tools;

use App\Models\User;
use App\Services\Ai\Drafts\GalatDraf;
use App\Services\Ai\Tools\Concerns\EksekusiDrafTool;
use App\Services\Ai\Tools\Concerns\PembuatanDrafTool;
use App\Services\Ai\Tools\Concerns\RingkasanDrafTool;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Tool tulis (buat_..., ubah_..., hapus_...): TIDAK PERNAH menulis data modul. Alurnya:
 *   argumen tervalidasi skema -> argumen terlindungi dibuang -> target (ubah/hapus) dicari lewat
 *   SppgScope + Policy -> payload divalidasi dry-run dengan Form Request modul (DraftValidator)
 *   -> AiDraft pending (berlaku config ai.drafts.ttl_minutes).
 * Masukan salah (galat skema dari AiAgentService, galat rujukan, galat Form Request) TIDAK dikembalikan ke LLM untuk
 * ditanyakan ulang: draf dibuat dari bagian yang valid, kolom bergalat dikosongkan dan dicatat (GalatDraf), lalu
 * ToolResult::perbaiki menghentikan loop agen; bot mengarahkan pengguna ke formulir Mini App.
 * Data tersimpan hanya setelah KONFIRMASI MANUSIA: tombol Simpan di Mini App (endpoint modul + ai_draft_id), atau
 * tombol Lanjutkan di chat Bot bila tool punya eksekusi() (AiDraftExecutor memanggil endpoint REST yang sama sebagai
 * sub-request atas nama pengguna penekan tombol; Policy + Form Request + Service dijalankan ulang).
 *
 * Subkelas mengisi $name, $description, $module, $action (C/U/D), $model, lalu:
 *   formRequest(): kelas Form Request store/update modul (null untuk hapus)
 *   fields(): ['properties' => [...], 'required' => [...]] skema kolom form
 *   routeParameter(): nama parameter rute model untuk Form Request update (mis. 'titikLayanan')
 *   rujukan(): opsional, nama data master -> ID di server (ResolverReferensi); ambigu = pilihan tertunda (tombol),
 *              tidak ditemukan / satuan salah = galat per kolom (draf "perlu diperbaiki", GalatDraf)
 *   toPayload(): opsional, memetakan argumen ke kolom form (mis. nama pemasok -> pemasok_id)
 *   eksekusi(): opsional, rute REST untuk menjalankan draf dari chat (null = hanya Mini App)
 *   ringkasan()/berbahaya()/olahHasil(): opsional, layar konfirmasi dan hasil
 *
 * Pipeline pembuatan draf, sisi eksekusi, dan penyajian ringkasan ada di trait
 * Concerns\PembuatanDrafTool, Concerns\EksekusiDrafTool, dan Concerns\RingkasanDrafTool;
 * kelas ini memuat hook subkelas dan execute() sebagai orkestratornya.
 */
abstract class WriteDraftTool extends BaseAiTool
{
    use EksekusiDrafTool;
    use PembuatanDrafTool;
    use RingkasanDrafTool;

    protected string $action = 'C';

    final public function isWrite(): bool
    {
        return true;
    }

    /** @return class-string<FormRequest>|null */
    abstract protected function formRequest(): ?string;

    /**
     * @return array{properties: array<string, array<string, mixed>>, required?: list<string>}
     */
    abstract protected function fields(): array;

    protected function routeParameter(): ?string
    {
        return null;
    }

    /**
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    protected function toPayload(User $user, array $arguments): array
    {
        return $arguments;
    }

    /**
     * Hook opsional resolusi rujukan nama -> ID di SERVER (App\Services\Ai\Referensi\ResolverReferensi), dipanggil
     * sebelum toPayload(). Kembalikan ToolResult untuk berhenti TANPA draf (hanya untuk penolakan hak, mis. hak baca
     * data master tidak ada), atau [argumen, slot pilihan tertunda, info untuk model, galat per kolom]. Slot pilihan
     * (rujukan ambigu) disimpan di payload `_pilihan` (hanya ID kandidat) dan dipilih pengguna lewat tombol. Galat per
     * kolom (nama tidak ditemukan, satuan tak cocok, angka tidak valid) membuat draf "perlu diperbaiki" (GalatDraf):
     * baris/kolom bermasalah dikosongkan, pengguna memperbaikinya di Mini App, LLM tidak ditanya lagi.
     *
     * @param  array<string, mixed>  $arguments
     * @return ToolResult|array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>, 3?: array<string, list<string>>}
     */
    protected function rujukan(User $user, array $arguments, ToolContext $context): ToolResult|array
    {
        return [$arguments, [], [], []];
    }

    /**
     * Hook opsional setelah validasi dry-run, sebelum draf disimpan: sesuaikan payload/keyakinan
     * (mis. kolom yang disimpulkan tool dari teks = keyakinan rendah, penanda sub-modul draf).
     * Tidak boleh menulis data modul. Bawaan: tidak mengubah apa pun.
     *
     * @param  array<string, mixed>  $payload
     * @param  array<string, float>  $confidence
     * @param  array<string, list<string>>  $errors
     * @return array{0: array<string, mixed>, 1: array<string, float>} [payload, keyakinan]
     */
    protected function afterValidation(array $payload, array $confidence, array $errors): array
    {
        return [$payload, $confidence];
    }

    /**
     * Hook opsional: sisipkan nilai yang HARUS berasal dari server (bukan LLM) ke payload, mis. `versi` record
     * target. Dipanggil setelah argumen terlindungi dibuang dan SEBELUM validasi dry-run.
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    protected function sisipkanDariServer(array $payload, ?Model $target): array
    {
        return $payload;
    }

    /**
     * Target draf ubah/hapus dari argumen (bawaan: `target_id` lewat findTarget). Subkelas boleh menerima rujukan lain
     * (mis. kata kunci) yang diselesaikan SERVER lewat query ber-scope SPPG + Policy; kembalikan ToolResult untuk
     * berhenti tanpa draf (mis. tidak ditemukan / lebih dari satu kandidat), null = tidak ditemukan.
     *
     * @param  array<string, mixed>  $arguments
     */
    protected function targetDariArgumen(User $user, array $arguments): Model|ToolResult|null
    {
        return $this->findTarget($user, (int) ($arguments['target_id'] ?? 0));
    }

    /** Cari record target lewat query ber-SppgScope (null = tidak ditemukan / SPPG lain). */
    protected function findTarget(User $user, int $id): ?Model
    {
        return $this->model === null ? null : $this->model::query()->find($id);
    }

    /** Policy per record target untuk draf ubah/hapus (bawaan: Policy update/delete model). */
    protected function izinkanTarget(User $user, Model $target): bool
    {
        return $this->allows($user, $this->action === 'U' ? 'update' : 'delete', $target);
    }

    /**
     * Pemeriksaan bisnis tambahan saat draf dibuat (pesan ramah untuk model), mis. Admin tidak dapat menonaktifkan
     * dirinya sendiri. Null = lolos. Tidak menggantikan aturan Service yang tetap dijalankan saat eksekusi.
     *
     * @param  array<string, mixed>  $payload
     */
    protected function tolakDraf(User $user, ?Model $target, array $payload): ?string
    {
        return null;
    }

    /**
     * Draf butuh SPPG untuk peran satu-SPPG; Admin tidak ditawari tool tulis modul ber-tenant (butuhSppg).
     * Investor (R-06a) baca saja: tidak pernah ditawari tool tulis walau matriks salah isi.
     */
    public function isAvailableFor(User $user): bool
    {
        if ($user->isInvestor()) {
            return false;
        }

        if ($this->butuhSppg() && $user->sppg_id === null) {
            return false;
        }

        return parent::isAvailableFor($user);
    }

    final public function execute(User $user, array $arguments, ToolContext $context): ToolResult
    {
        if (! $this->isAvailableFor($user)) {
            return ToolResult::denied();
        }

        $siap = $this->siapkanAwal($user, $arguments, $context);

        if ($siap instanceof ToolResult) {
            return $siap;
        }

        [$confidence, $target, $arguments, $pilihan, $infoPilihan, $galat] = $siap;

        [$payload] = PenyaringArgumenTerlindungi::stripProtectedFor($this, $this->toPayload($user, $arguments));
        $payload = GalatDraf::kosongkan($payload, $galat);

        $payload = $this->sisipkanDariServer($payload, $target);

        if (($tolak = $this->tolakDraf($user, $target, $payload)) !== null) {
            return ToolResult::invalid($tolak);
        }

        $validasi = $this->validasiDanGalat($user, ['payload' => $payload, 'confidence' => $confidence, 'target' => $target, 'galat' => $galat, 'pilihan' => $pilihan]);

        if ($validasi instanceof ToolResult) {
            return $validasi;
        }

        [$payload, $scores, $errors, $galat] = $validasi;
        [$payload, $scores] = $this->afterValidation($payload, $scores, $errors);

        return $this->buatDraf($user, $context, ['payload' => $payload, 'scores' => $scores, 'target' => $target, 'galat' => $galat, 'errors' => $errors, 'pilihan' => $pilihan, 'infoPilihan' => $infoPilihan]);
    }
}
