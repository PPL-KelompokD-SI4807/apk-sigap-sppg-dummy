<?php

namespace App\Services\Ai\Drafts;

use App\Enums\AksiAiDraft;
use App\Enums\StatusAiDraft;
use App\Models\AiDraft;
use App\Models\Scopes\SppgScope;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Symfony\Component\HttpKernel\Exception\ConflictHttpException;
use Symfony\Component\HttpKernel\Exception\GoneHttpException;

/**
 * Siklus hidup AiDraft (FR-11): dibuat oleh tool tulis, dibaca/dibuang HANYA oleh pemiliknya
 * (SPPG sama; Admin = draf tanpa SPPG), kedaluwarsa setelah config ai.drafts.ttl_minutes, dikonfirmasi oleh
 * AiDraftConfirmer saat endpoint modul menyimpan data dengan ai_draft_id, atau dijalankan lewat tombol
 * konfirmasi Bot (App\Services\Ai\Eksekusi\AiDraftExecutor).
 */
class DraftService
{
    /**
     * @param  array{user: User, module: string, action: AksiAiDraft, payload: array<string, mixed>,
     *               confidence: array<string, float>, interactionId?: ?int, targetId?: ?int,
     *               tool?: ?string, sidikTarget?: ?string}  $data
     *
     * @throws DraftLimitException
     */
    public function create(array $data): AiDraft
    {
        $user = $data['user'];
        $module = $data['module'];
        $action = $data['action'];
        $payload = $data['payload'];
        $confidence = $data['confidence'];
        $interactionId = $data['interactionId'] ?? null;
        $targetId = $data['targetId'] ?? null;
        $tool = $data['tool'] ?? null;
        $sidikTarget = $data['sidikTarget'] ?? null;

        // Investor baca saja (R-06a). Peran satu-SPPG wajib punya SPPG; Admin (lintas SPPG) memiliki draf tanpa SPPG.
        if ($user->isInvestor() || ($user->sppg_id === null && ! $user->isAdmin())) {
            throw new DraftLimitException('Draf AI membutuhkan SPPG pengguna.');
        }

        return DB::transaction(function () use ($user, $module, $action, $payload, $confidence, $interactionId, $targetId, $tool, $sidikTarget): AiDraft {
            $this->expireFor($user);

            $pending = $this->ownQuery($user)->pending()->where('expires_at', '>', now())->lockForUpdate()->count();
            $max = (int) config('ai.drafts.max_pending_per_user', 10);

            if ($pending >= $max) {
                throw new DraftLimitException("Batas {$max} draf menunggu konfirmasi tercapai. Simpan atau buang draf lama di Mini App.");
            }

            $draft = new AiDraft([
                'ai_interaction_id' => $interactionId,
                'module' => $module,
                'action' => $action,
                'target_id' => $targetId,
                'payload' => $payload,
                'confidence' => $confidence,
                'status' => StatusAiDraft::Pending,
                'expires_at' => now()->addMinutes(max(1, (int) config('ai.drafts.ttl_minutes', 30))),
            ]);
            // Pemilik, SPPG, nama tool, dan sidik target selalu dari server, tidak pernah dari argumen model.
            $draft->forceFill([
                'sppg_id' => $user->isAdmin() ? null : $user->sppg_id,
                'user_id' => $user->getKey(),
                'tool' => $tool,
                'sidik_target' => $sidikTarget,
            ]);
            $draft->save();

            return $draft;
        });
    }

    /** Draf milik $user (SPPG sama). Null bila tidak ada / milik orang lain / SPPG lain. */
    public function findOwned(User $user, string $uuid): ?AiDraft
    {
        if (preg_match('/^[0-9a-fA-F]{8}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{4}-[0-9a-fA-F]{12}$/', $uuid) !== 1) {
            return null;
        }

        return $this->ownQuery($user)->where('uuid', strtolower($uuid))->first();
    }

    /**
     * Draf yang masih dapat dipakai; 410 bila kedaluwarsa/dipakai/dibuang.
     */
    public function assertUsable(AiDraft $draft): AiDraft
    {
        if ($draft->status->terbuka() && $draft->isKedaluwarsa()) {
            $draft->forceFill(['status' => StatusAiDraft::Expired])->save();
        }

        return match ($draft->status) {
            StatusAiDraft::Pending, StatusAiDraft::MenungguKonfirmasiUlang => $draft,
            StatusAiDraft::Expired => throw new GoneHttpException('Draf sudah kedaluwarsa. Kirim ulang pesan ke bot atau isi formulir manual.'),
            StatusAiDraft::Confirmed => throw new GoneHttpException('Draf sudah disimpan sebelumnya.'),
            StatusAiDraft::Discarded, StatusAiDraft::Cancelled => throw new GoneHttpException('Draf sudah dibuang.'),
            StatusAiDraft::Gagal => throw new GoneHttpException('Draf tidak dapat dipakai lagi. Kirim ulang permintaan ke bot atau isi formulir manual.'),
        };
    }

    /** Buang draf pending (idempoten). Draf terkonfirmasi tidak dapat dibuang (409). */
    public function discard(AiDraft $draft): void
    {
        if ($draft->status === StatusAiDraft::Confirmed) {
            throw new ConflictHttpException('Draf sudah disimpan dan tidak dapat dibuang.');
        }

        if (! in_array($draft->status, [StatusAiDraft::Discarded, StatusAiDraft::Cancelled, StatusAiDraft::Gagal], true)) {
            $draft->forceFill(['status' => StatusAiDraft::Discarded])->save();
        }
    }

    /** @return Collection<int, AiDraft> draf pending yang belum kedaluwarsa, terbaru dulu. */
    public function pendingFor(User $user): Collection
    {
        $this->expireFor($user);

        return $this->ownQuery($user)->pending()->where('expires_at', '>', now())
            ->orderByDesc('id')->limit((int) config('ai.drafts.max_pending_per_user', 10))->get();
    }

    /** Tandai expired semua draf pending yang lewat masa berlaku (seluruh sistem bila $user null). */
    public function expireFor(?User $user = null): int
    {
        $query = $user === null
            ? AiDraft::query()->withoutGlobalScope(SppgScope::class)
            : $this->ownQuery($user);

        return $query->sudahKedaluwarsa()->update(['status' => StatusAiDraft::Expired->value, 'updated_at' => now()]);
    }

    /** @return Builder<AiDraft> */
    private function ownQuery(User $user)
    {
        $query = AiDraft::query()
            ->withoutGlobalScope(SppgScope::class)
            ->where('user_id', $user->getKey());

        // Admin: draf tanpa SPPG. Peran lain: SPPG penempatan (tanpa SPPG -> tidak ada draf, fail closed).
        return $user->isAdmin()
            ? $query->whereNull('sppg_id')
            : $query->where('sppg_id', $user->sppg_id ?? 0);
    }
}
