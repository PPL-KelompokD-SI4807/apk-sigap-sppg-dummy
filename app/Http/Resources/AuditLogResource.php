<?php

namespace App\Http\Resources;

use App\Models\AuditLog;
use App\Support\ModulAudit;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Satu baris log audit untuk Admin. nilai_lama/nilai_baru disaring dan disamarkan saat ditampilkan
 * (ModulAudit::saring & ModulAudit::samarkan) sehingga kolom auditExclude/hidden/sensitif dibuang
 * dan kolom data pribadi per model (catatan_alergi, nama_pic, payload draf AI) disamarkan.
 * IP dan user agent sengaja tidak ditampilkan.
 *
 * @mixin AuditLog
 */
class AuditLogResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var AuditLog $log */
        $log = $this->resource;

        $nilaiLama = ModulAudit::samarkan(ModulAudit::saring($log->old_values, $log->auditable_type), $log->auditable_type);
        $nilaiBaru = ModulAudit::samarkan(ModulAudit::saring($log->new_values, $log->auditable_type), $log->auditable_type);

        return [
            'id' => $log->id,
            'waktu' => $log->created_at?->toIso8601String(),
            'pengguna' => $log->user_id === null ? null : [
                'id' => $log->user_id,
                'nama' => $log->relationLoaded('user') ? $log->user?->name : null,
            ],
            'sppg_id' => $log->sppg_id,
            'sumber' => $log->sumber,
            'modul' => ModulAudit::slug($log->auditable_type),
            'modul_label' => ModulAudit::label($log->auditable_type),
            'rekaman_id' => $log->auditable_id,
            'aksi' => $log->event,
            'nilai_lama' => $nilaiLama,
            'nilai_baru' => $nilaiBaru,
        ];
    }
}
