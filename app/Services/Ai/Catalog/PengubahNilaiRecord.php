<?php

namespace App\Services\Ai\Catalog;

use BackedEnum;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use UnitEnum;

/**
 * Pengubahan nilai kolom record menjadi nilai aman untuk LLM (bagian RecordPresenter):
 * enum menjadi nilainya, tanggal diformat zona operasional, angka desimal/rupiah dinormalkan,
 * teks dibersihkan TextRedactor::teksAman, dan struktur bersarang disaring kolom sensitifnya.
 */
final class PengubahNilaiRecord
{
    /**
     * @param  array{model?: ?Model, column?: ?string, rupiah?: bool, maxText?: int}  $context
     */
    public static function value(mixed $value, array $context = []): mixed
    {
        $context += ['model' => null, 'column' => null, 'rupiah' => false, 'maxText' => TextRedactor::MAKS_TEKS];

        return match (true) {
            $value instanceof BackedEnum => $value->value,
            $value instanceof UnitEnum => $value->name,
            $value instanceof CarbonInterface => self::dateValue($value, $context['model'], $context['column']),
            is_array($value) => self::nested($value, 0, $context['maxText']),
            is_bool($value), $value === null, is_int($value) => $value,
            is_float($value) => $context['rupiah'] ? (int) round($value) : $value,
            is_string($value) => self::stringValue($value, $context),
            default => null,
        };
    }

    /**
     * @param  array{model: ?Model, column: ?string, rupiah: bool, maxText: int}  $context
     */
    private static function stringValue(string $value, array $context): string|int|float
    {
        $column = (string) $context['column'];

        if (str_starts_with($column, 'jam_') && preg_match('/^\d{2}:\d{2}(:\d{2})?$/', $value) === 1) {
            return substr($value, 0, 5);
        }

        if (is_numeric($value) && str_starts_with(self::columnCast($context['model'], $context['column']), 'decimal')) {
            return $context['rupiah'] ? (int) round((float) $value) : (float) $value;
        }

        return TextRedactor::teksAman($value, $context['maxText']);
    }

    private static function dateValue(CarbonInterface $value, ?Model $model, ?string $column): string
    {
        $cast = self::columnCast($model, $column);

        if ($cast === 'date' || str_starts_with($cast, 'date:')) {
            return $value->toDateString();
        }

        return Carbon::instance($value)->setTimezone((string) config('operasional.timezone', 'Asia/Jakarta'))->format('Y-m-d H:i');
    }

    private static function columnCast(?Model $model, ?string $column): string
    {
        return $model !== null && $column !== null ? (string) ($model->getCasts()[$column] ?? '') : '';
    }

    /**
     * @param  array<mixed>  $value
     * @return array<mixed>
     */
    private static function nested(array $value, int $depth, int $maxText): array
    {
        $out = [];

        foreach ($value as $key => $item) {
            if (is_string($key) && (preg_match(TextRedactor::KOLOM_TERLARANG, $key) === 1 || $key === 'sppg_id')) {
                continue;
            }

            $out[$key] = match (true) {
                is_array($item) => $depth >= 3 ? null : self::nested($item, $depth + 1, $maxText),
                is_string($item) => TextRedactor::teksAman($item, $maxText),
                is_scalar($item) || $item === null => $item,
                default => null,
            };
        }

        return $out;
    }
}
