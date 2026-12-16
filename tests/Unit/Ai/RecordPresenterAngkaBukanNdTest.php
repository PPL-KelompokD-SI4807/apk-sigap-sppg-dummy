<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Catalog\RecordPresenter;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/**
 * Angka yang tampak seperti digit tetapi bukan kategori Nd (superskrip, subskrip, berlingkar, berkurung, bertitik,
 * dingbat) harus tetap disamarkan sebagai NIK/HP (temuan pasca-deadline #145). Semua data contoh fiktif.
 */
class RecordPresenterAngkaBukanNdTest extends TestCase
{
    /** @return array<string, array{0: string}> deret sepuluh angka yang bukan Nd */
    public static function angkaBukanNd(): array
    {
        return [
            'superskrip' => ['⁰¹²³⁴⁵⁶⁷⁸⁹'],
            'subskrip' => ['₀₁₂₃₄₅₆₇₈₉'],
            'berlingkar' => ['⓪①②③④⑤⑥⑦⑧⑨'],
            'berkurung' => ['⑴⑵⑶⑷⑸⑹⑺⑻⑼⑴'],
            'bertitik' => ['⒈⒉⒊⒋⒌⒍⒎⒏⒐⒈'],
            'dingbat berlingkar' => ['❶❷❸❹❺❻❼❽❾❶'],
            'dingbat sans-serif' => ['➀➁➂➃➄➅➆➇➈➀'],
        ];
    }

    #[DataProvider('angkaBukanNd')]
    public function test_deret_angka_bukan_nd_disamarkan(string $deret): void
    {
        $this->assertSame('hp '.RecordPresenter::REDACTED, RecordPresenter::redactContact("hp {$deret}"));
    }

    public function test_angka_bukan_nd_bercampur_digit_biasa_disamarkan(): void
    {
        $this->assertSame('hp '.RecordPresenter::REDACTED, RecordPresenter::redactContact('hp 0812①②③④⑤⑥'));
        $this->assertSame('hp '.RecordPresenter::REDACTED, RecordPresenter::redactContact('hp 0812²³⁴⁵⁶⁷⁸⁹'));
    }
}
