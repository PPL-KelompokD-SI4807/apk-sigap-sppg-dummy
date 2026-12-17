<?php

namespace App\Services\LaporanBgn;

use App\Models\AuditLog;
use App\Models\Sppg;
use App\Models\User;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\App;

/** Satu catatan audit laporan BGN (siapa, jenis, periode, SPPG; tanpa isi data). */
final class CatatanAuditLaporan
{
    public readonly string $event;

    public readonly Model $objek;

    /** @var array<string, mixed> */
    public readonly array $nilai;

    /** @param array<string, mixed> $nilai */
    public function __construct(string $event, Model $objek, array $nilai)
    {
        $this->event = $event;
        $this->objek = $objek;
        $this->nilai = $nilai;
    }

    public function simpan(User $pengguna, Sppg $sppg): void
    {
        $request = App::runningInConsole() && ! App::runningUnitTests() ? null : request();
        $log = new AuditLog;
        $log->forceFill([
            'sppg_id' => $sppg->getKey(),
            'user_id' => $pengguna->getKey(),
            'event' => $this->event,
            'auditable_type' => $this->objek->getMorphClass(),
            'auditable_id' => $this->objek->getKey(),
            'old_values' => null,
            'new_values' => $this->nilai,
            'ip' => $request?->ip(),
            'user_agent' => $request ? mb_substr((string) $request->userAgent(), 0, 512) : null,
            'sumber' => AuditLog::currentSource() ?? ($request ? 'web' : 'sistem'),
        ]);
        $log->save();
    }
}
