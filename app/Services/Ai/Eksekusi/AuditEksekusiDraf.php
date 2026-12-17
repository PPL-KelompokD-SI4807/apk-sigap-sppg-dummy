<?php

namespace App\Services\Ai\Eksekusi;

use App\Models\AiDraft;
use App\Models\AuditLog;
use App\Models\User;

/**
 * Jejak audit eksekusi draf dari tombol Bot (sumber `ai`): pengguna, tool, aksi, kode hasil,
 * status HTTP, id hasil. Tanpa payload, token, tautan, atau teks pengguna.
 */
final class AuditEksekusiDraf
{
    /**
     * @param  array{kode: string, http?: ?int, hasil?: array<string, int|string|bool|null>}  $detail
     */
    public static function catat(User $user, AiDraft $draft, array $detail): void
    {
        ['sppg_id' => $sppgId, 'tool' => $tool, 'module' => $module, 'action' => $action, 'target_id' => $targetId]
            = $draft->only(['sppg_id', 'tool', 'module', 'action', 'target_id']);
        $log = new AuditLog;
        $log->forceFill([
            'sppg_id' => $sppgId,
            'user_id' => (int) $user->getKey(),
            'event' => 'ai_eksekusi_draf',
            'auditable_type' => $draft->getMorphClass(),
            'auditable_id' => (int) $draft->getKey(),
            'old_values' => null,
            'new_values' => array_filter([
                'tool' => $tool,
                'modul' => $module,
                'aksi' => $action->value,
                'target_id' => $targetId === null ? null : (int) $targetId,
                'hasil' => $detail['kode'],
                'http' => $detail['http'] ?? null,
                'lewat' => 'bot',
            ] + array_intersect_key($detail['hasil'] ?? [], array_flip(['id', 'undangan_id', 'status'])), fn ($v) => $v !== null),
            'ip' => null,
            'user_agent' => null,
            'sumber' => 'ai',
        ])->save();
    }
}
