<?php

namespace Database\Factories;

use App\Enums\KelompokSasaran;
use App\Models\Sppg;
use App\Models\StandarGizi;
use Illuminate\Database\Eloquent\Factories\Factory;

/**
 * @extends Factory<StandarGizi>
 */
class StandarGiziFactory extends Factory
{
    protected $model = StandarGizi::class;

    /** @return array<string, mixed> */
    public function definition(): array
    {
        $hasil = ['sppg_id' => Sppg::factory(), 'kelompok_sasaran' => KelompokSasaran::Siswa];
        $rentang = ['energi' => [550, 700], 'protein' => [18, 28], 'lemak' => [15, 25], 'karbohidrat' => [80, 100], 'serat' => [6, 12]];

        foreach ($rentang as $zat => [$minimum, $maksimum]) {
            $hasil[$zat.'_min'] = $minimum;
            $hasil[$zat.'_max'] = $maksimum;
        }

        return $hasil;
    }
}
