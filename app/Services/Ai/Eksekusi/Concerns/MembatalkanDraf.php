<?php

namespace App\Services\Ai\Eksekusi\Concerns;

use App\Enums\StatusAiDraft;
use App\Models\AiDraft;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Ai\ActingUser;
use App\Services\Ai\Eksekusi\AuditEksekusiDraf;
use App\Services\Ai\Eksekusi\HasilEksekusi;
use Throwable;

/**
 * Pembatalan seputar eksekusi draf dari chat (bagian AiDraftExecutor): cabut hasil aksi yang
 * rahasianya gagal sampai ke pengguna, dan batalkan draf terbuka dari tombol Bot.
 */
trait MembatalkanDraf
{
    /**
     * Cabut hasil aksi yang rahasianya gagal dikirim ke pengguna (mis. undangan yang tautannya tidak sampai). Hanya
     * draf confirmed milik pengguna yang dijalankan lewat bot; aksi pencabutan memakai hak yang sama (tool::cabutHasil)
     * dan dicatat audit `ai`. Tidak pernah menyentuh/menulis rahasia.
     */
    public function cabutHasilRahasia(User $user, AiDraft $draft): bool
    {
        $tool = $this->resolver->resolve($draft);
        ['user_id' => $pemilikId, 'status' => $status, 'hasil' => $hasil] = $draft->only(['user_id', 'status', 'hasil']);
        $hasil = (array) $hasil;

        if ($tool === null || (int) $pemilikId !== (int) $user->getKey() || $status !== StatusAiDraft::Confirmed
            || ($hasil['lewat'] ?? null) !== 'bot') {
            return false;
        }

        try {
            $dicabut = (bool) AuditLog::withSource('ai', fn () => ActingUser::run($user, fn () => $tool->cabutHasil($user, $draft)));
        } catch (Throwable $e) {
            report($e);

            return false;
        }

        if ($dicabut) {
            $draft->forceFill(['hasil' => $hasil + ['dicabut_otomatis' => true]])->save();
            AuditEksekusiDraf::catat($user, $draft, ['kode' => 'rahasia_gagal_dikirim_dicabut', 'hasil' => (array) $draft->hasil]);
        }

        return $dicabut;
    }

    /** Batal dari chat: draf terbuka milik pengguna -> cancelled (idempoten). */
    public function batalkan(User $user, int $draftId): bool
    {
        $query = AiDraft::query()->withoutGlobalScopes();
        $query->whereKey($draftId);
        $query->where('user_id', $user->getKey());
        $query->whereIn('status', StatusAiDraft::nilaiTerbuka());
        $berhasil = $query->update(['status' => StatusAiDraft::Cancelled->value, 'hasil' => json_encode(['kode' => HasilEksekusi::DIBATALKAN]), 'updated_at' => now()]) === 1;

        if ($berhasil && ($draft = AiDraft::query()->withoutGlobalScopes()->find($draftId)) !== null) {
            AuditEksekusiDraf::catat($user, $draft, ['kode' => HasilEksekusi::DIBATALKAN]);
        }

        return $berhasil;
    }
}
