<?php

namespace App\Http\Resources\Concerns;

use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;

/** Format waktu ISO 8601 pada zona bisnis (Asia/Jakarta) untuk respons API. */
trait FormatsWib
{
    protected function wib(?CarbonInterface $waktu): ?string
    {
        if ($waktu === null) {
            return null;
        }

        $zona = (string) config('operasional.timezone', 'Asia/Jakarta');
        $lokal = $waktu->copy()->setTimezone($zona);

        return $lokal->toIso8601String();
    }

    /** @return array{created_at: ?string, updated_at: ?string} */
    protected function capWaktuWib(Model $model): array
    {
        return [
            'created_at' => $this->wib($model->created_at),
            'updated_at' => $this->wib($model->updated_at),
        ];
    }
}
