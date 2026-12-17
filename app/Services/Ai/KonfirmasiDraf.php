<?php

namespace App\Services\Ai;

use App\Enums\AksiAiDraft;
use App\Models\AiDraft;
use App\Models\User;
use InvalidArgumentException;

/**
 * Konteks konfirmasi satu AiDraft dari endpoint modul (AiDraftConfirmer): draf yang diklaim,
 * pengguna pengonfirmasi, modul endpoint, dan target aksi tulisnya.
 *
 * Tanpa targetId berarti aksi store (draf create); dengan targetId berarti update untuk record
 * yang sama. Aksi dapat ditegaskan eksplisit (mis. delete) dan resource menandai sub-modul
 * endpoint agar draf sub-modul lain tidak dapat dikonfirmasi lewat endpoint ini.
 */
final class KonfirmasiDraf
{
    public readonly ?string $uuid;

    public readonly User $user;

    public readonly string $module;

    public readonly ?int $targetId;

    public readonly ?AksiAiDraft $action;

    public readonly ?string $resource;

    /**
     * @param  array{uuid?: ?string, user: User, module: string, targetId?: ?int, action?: ?AksiAiDraft, resource?: ?string}  $isi
     */
    public function __construct(array $isi)
    {
        if (! ($isi['user'] ?? null) instanceof User || ! is_string($isi['module'] ?? null)) {
            throw new InvalidArgumentException('Konfirmasi draf wajib memuat pengguna dan modul endpoint.');
        }

        $this->uuid = $isi['uuid'] ?? null;
        $this->user = $isi['user'];
        $this->module = $isi['module'];
        $this->targetId = $isi['targetId'] ?? null;
        $this->action = $isi['action'] ?? null;
        $this->resource = $isi['resource'] ?? null;
    }

    /** Draf ini cocok dengan konteks endpoint (aksi diturunkan dari target bila tidak ditegaskan). */
    public function cocok(AiDraft $draft): bool
    {
        $action = $this->action ?? ($this->targetId === null ? AksiAiDraft::Create : AksiAiDraft::Update);

        return $draft->cocokUntukKonfirmasi($this->user, $this->module, [
            'action' => $action,
            'target_id' => $this->targetId,
            'resource' => $this->resource,
        ]);
    }

    /** Konteks yang sama untuk konfirmasi hapus dengan uuid dan pengguna dari request. */
    public function untukHapus(?string $uuid, ?User $user): self
    {
        return new self([
            'uuid' => $uuid,
            'user' => $user,
            'module' => $this->module,
            'targetId' => $this->targetId,
            'action' => AksiAiDraft::Delete,
            'resource' => $this->resource,
        ]);
    }
}
