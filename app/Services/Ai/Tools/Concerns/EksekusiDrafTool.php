<?php

namespace App\Services\Ai\Tools\Concerns;

use App\Enums\AksiAiDraft;
use App\Models\AiDraft;
use App\Models\User;
use App\Services\Ai\Drafts\DraftValidationResult;
use App\Services\Ai\Drafts\DraftValidator;
use App\Services\Ai\Eksekusi\SpesifikasiEksekusi;
use Carbon\CarbonInterface;
use Illuminate\Contracts\Auth\Access\Gate as GateContract;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Sisi eksekusi draf tool tulis (bagian WriteDraftTool): identitas draf (penanda sub-modul,
 * aksi, kebutuhan SPPG), cara menjalankan dari tombol konfirmasi Bot, sidik keadaan target,
 * body sub-request, olah hasil, pencabutan hasil, dan validasi ulang draf tersimpan.
 *
 * Memakai properti dan hook kelas pemakai: $action, formRequest(), routeParameter(),
 * findTarget(), izinkanTarget().
 */
trait EksekusiDrafTool
{
    /** Penanda sub-modul pada draf (`_resource`), null = sumber daya bawaan modul. */
    public function draftResource(): ?string
    {
        return null;
    }

    /**
     * Draf wajib ber-SPPG (peran satu-SPPG). False hanya untuk tool lintas SPPG milik Admin (mis. modul pengguna),
     * yang drafnya tidak terikat SPPG. Tool modul ber-tenant untuk Admin (memilih SPPG tujuan) = titik ekstensi tahap 2.
     */
    protected function butuhSppg(): bool
    {
        return true;
    }

    /** Cara menjalankan draf dari tombol konfirmasi Bot; null = hanya lewat Mini App ("Periksa & Simpan"). */
    public function eksekusi(): ?SpesifikasiEksekusi
    {
        return null;
    }

    /** Aksi berbahaya -> konfirmasi DUA LANGKAH + peringatan tegas. Bawaan: semua hapus. */
    public function berbahaya(AiDraft $draft): bool
    {
        return $this->action === 'D';
    }

    /**
     * Sidik keadaan target (diisi server saat draf ubah/hapus dibuat dan dihitung ulang saat dijalankan). Berbeda =
     * data berubah sejak draf dibuat -> draf tidak dijalankan. Bawaan: versi (bila ada) + updated_at.
     */
    protected function sidikTarget(Model $target): ?string
    {
        $diubah = $target->getAttribute('updated_at');

        return substr(hash('sha256', implode('|', [
            $target->getKey(),
            (string) $target->getAttribute('versi'),
            $diubah instanceof CarbonInterface ? $diubah->getTimestamp() : (string) $diubah,
        ])), 0, 16);
    }

    /**
     * Sidik target SAAT INI untuk draf ubah/hapus (dipanggil di dalam ActingUser::run): null = draf tanpa target,
     * false = target tidak ditemukan / di luar scope.
     */
    public function sidikTargetSaatIni(User $user, AiDraft $draft): string|false|null
    {
        if ($draft->target_id === null) {
            return null;
        }

        $target = $this->findTarget($user, (int) $draft->target_id);

        if ($target === null) {
            return false;
        }

        return $this->izinkanTarget($user, $target) ? (string) $this->sidikTarget($target) : false;
    }

    /**
     * Body sub-request eksekusi: payload TERSIMPAN disaring ke kunci aturan Form Request (bila ada), tanpa kunci
     * cadangan draf (`_resource`, `_peringatan`).
     *
     * @return array<string, mixed>
     */
    public function bodyEksekusi(AiDraft $draft, ?DraftValidationResult $cek): array
    {
        $payload = (array) $draft->payload;
        $payload = $cek === null ? ($this->formRequest() === null ? [] : $payload) : $cek->saring($payload);

        return array_filter($payload, fn ($kunci) => ! is_string($kunci) || ! str_starts_with($kunci, '_'), ARRAY_FILTER_USE_KEY);
    }

    /**
     * Olah respons sukses sub-request: [hasil yang BOLEH disimpan (id/status saja), pesan rahasia untuk pengguna
     * atau null]. Bawaan: id data hasil bila ada, tanpa rahasia.
     *
     * @param  array<string, mixed>  $json
     * @return array{0: array<string, int|string|bool|null>, 1: ?string}
     */
    public function olahHasil(array $json, AiDraft $draft): array
    {
        $id = $json['data']['id'] ?? null;

        return [is_int($id) ? ['id' => $id] : [], null];
    }

    /**
     * Batalkan hasil aksi yang sudah dijalankan bila rahasianya gagal sampai ke pengguna (dipanggil di dalam
     * ActingUser::run + sumber audit `ai`). Bawaan: tidak didukung (false).
     */
    public function cabutHasil(User $user, AiDraft $draft): bool
    {
        return false;
    }

    public function draftAction(): AksiAiDraft
    {
        return match ($this->action) {
            'U' => AksiAiDraft::Update,
            'D' => AksiAiDraft::Delete,
            default => AksiAiDraft::Create,
        };
    }

    /**
     * Validasi ulang draf tersimpan (GET /ai-drafts/{uuid}, eksekusi Bot) dengan aturan Form Request terkini.
     * Null bila modul tidak memakai Form Request (hapus).
     */
    public function revalidate(User $user, AiDraft $draft): ?DraftValidationResult
    {
        if ($this->formRequest() === null) {
            return null;
        }

        $routeParameters = [];

        if ($draft->target_id !== null && $this->routeParameter() !== null) {
            $target = $this->findTarget($user, (int) $draft->target_id);

            if ($target === null) {
                return new DraftValidationResult(['authorized' => false]);
            }

            $routeParameters = [$this->routeParameter() => $target];
        }

        return app(DraftValidator::class)->validate($this->formRequest(), (array) $draft->payload, $user, ['routeParameters' => $routeParameters, 'modelConfidence' => (array) $draft->confidence]);
    }

    /** Akses Gate untuk subkelas (Policy kelas/record). */
    protected function gate(User $user): GateContract
    {
        return Gate::forUser($user);
    }
}
