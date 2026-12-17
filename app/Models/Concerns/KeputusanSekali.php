<?php

namespace App\Models\Concerns;

use Illuminate\Database\Eloquent\Model;
use LogicException;

/**
 * Pengajuan imutabel yang hanya boleh diputuskan sekali (snapshot tidak pernah berubah):
 * - delete selalu ditolak (tanpa soft delete);
 * - update hanya boleh satu transisi `diajukan` -> status final lain yang menyentuh kolom
 *   keputusan saja.
 *
 * Model pemakai wajib mendefinisikan konstanta:
 * - `STATUS_KEPUTUSAN`: kelas enum status (string-backed, punya kasus `Diajukan` dan `values()`);
 * - `PESAN_UBAH_DITOLAK` dan `PESAN_HAPUS_DITOLAK`: pesan LogicException masing-masing.
 *
 * @mixin Model
 */
trait KeputusanSekali
{
    /** Kolom yang boleh berubah pada transisi keputusan. */
    private const KOLOM_KEPUTUSAN = ['status', 'diputuskan_oleh', 'diputuskan_pada', 'catatan_keputusan', 'updated_at'];

    protected static function bootKeputusanSekali(): void
    {
        static::updating(function (Model $model): void {
            $dirty = array_keys($model->getDirty());

            if ($dirty === []) {
                return;
            }

            $kelasStatus = static::STATUS_KEPUTUSAN;
            $asal = $model->getOriginal('status');
            $baru = $model->getAttribute('status');
            $baru = $baru instanceof $kelasStatus ? $baru->value : $baru;
            $asal = $asal instanceof $kelasStatus ? $asal->value : $asal;

            if ($asal !== $kelasStatus::Diajukan->value
                || $baru === $kelasStatus::Diajukan->value
                || ! in_array($baru, $kelasStatus::values(), true)
                || array_diff($dirty, self::KOLOM_KEPUTUSAN) !== []) {
                throw new LogicException(static::PESAN_UBAH_DITOLAK);
            }
        });

        static::deleting(fn () => throw new LogicException(static::PESAN_HAPUS_DITOLAK));
    }
}
