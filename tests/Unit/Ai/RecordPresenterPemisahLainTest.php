<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Catalog\RecordPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * NIK/HP yang dipisah tanda Unicode di luar spasi/titik/\p{Pd} (minus U+2212, titik tengah, bullet, garis bawah, dst.)
 * harus tetap disamarkan (temuan pasca-deadline #145). Semua data contoh fiktif.
 */
class RecordPresenterPemisahLainTest extends TestCase
{
    private const NIK = '3201012345678901';

    private const HP = '081234567890';

    /** @return array<string, array{0: string}> pemisah antar kelompok digit */
    public static function pemisahLain(): array
    {
        return [
            'U+2212 tanda minus' => ["\u{2212}"],
            'U+00B7 titik tengah' => ["\u{00B7}"],
            'U+2022 bullet' => ["\u{2022}"],
            'U+2219 bullet operator' => ["\u{2219}"],
            'U+22C5 dot operator' => ["\u{22C5}"],
            'U+2027 titik pemenggal kata' => ["\u{2027}"],
            'U+2024 one dot leader' => ["\u{2024}"],
            'U+2E31 pemisah kata titik tengah' => ["\u{2E31}"],
            'U+FE52 titik kecil' => ["\u{FE52}"],
            'U+30FB katakana titik tengah' => ["\u{30FB}"],
            'U+FF65 katakana titik tengah halfwidth' => ["\u{FF65}"],
            'U+066C pemisah ribuan Arab' => ["\u{066C}"],
            'U+005F garis bawah' => ['_'],
            'U+203F undertie' => ["\u{203F}"],
        ];
    }

    #[DataProvider('pemisahLain')]
    public function test_nik_dan_hp_dengan_pemisah_unicode_lain_tetap_disamarkan(string $pemisah): void
    {
        $nik = implode($pemisah, str_split(self::NIK, 4));
        $hp = implode($pemisah, str_split(self::HP, 4));

        foreach (["hp {$hp}", "NIK {$nik}", "hubungi {$hp} atau {$nik}"] as $masukan) {
            $hasil = RecordPresenter::redactContact($masukan);

            $this->assertStringContainsString(RecordPresenter::REDACTED, $hasil);
            $this->assertDoesNotMatchRegularExpression('/\d{3}/', $hasil, "digit lolos: {$hasil}");
        }
    }
}
