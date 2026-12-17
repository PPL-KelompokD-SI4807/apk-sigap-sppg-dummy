<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Catalog\RecordPresenter;

/** Aserti bersama penyamaran kontak: penanda REDACTED muncul dan tidak ada deret digit yang lolos. */
trait MemastikanPenyamaran
{
    private function assertHasilTersamar(string $hasil): void
    {
        $this->assertStringContainsString(RecordPresenter::REDACTED, $hasil);
        $this->assertDoesNotMatchRegularExpression('/\d{3}/', $hasil, "digit lolos: {$hasil}");
    }
}
