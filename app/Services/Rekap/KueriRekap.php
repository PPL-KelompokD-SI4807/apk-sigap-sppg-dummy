<?php

namespace App\Services\Rekap;

use App\Models\Scopes\SppgScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;

/** Kueri dasar bagian rekap: filter sppg_id eksplisit (aman dari scheduler/console). */
final class KueriRekap
{
    public static function zona(): string
    {
        return (string) config('operasional.timezone', 'Asia/Jakarta');
    }

    /**
     * @param  class-string<Model>  $model
     * @return Builder<Model>
     */
    public static function untuk(string $model, int $sppgId): Builder
    {
        return $model::query()->withoutGlobalScope(SppgScope::class)->where((new $model)->qualifyColumn('sppg_id'), $sppgId);
    }

    /** Nominal desimal -> sen (integer) agar penjumlahan bebas galat float. */
    public static function sen(mixed $nominal): int
    {
        return (int) round(((float) $nominal) * 100);
    }

    public static function rupiah(int $sen): string
    {
        return number_format($sen / 100, 2, '.', '');
    }
}
