<?php

namespace Tests\Support;

use Illuminate\Testing\TestResponse;

/**
 * Asersi JSON login web: beberapa path sekaligus dalam satu panggilan, agar
 * rantai assertJsonPath panjang tidak disalin di kelas turunan.
 */
trait BantuanAsersiJsonWeb
{
    /**
     * Asersi beberapa jalur JSON sekaligus tanpa rantai assertJsonPath panjang.
     *
     * @param  array<string, mixed>  $jalurNilai
     */
    protected function assertJsonPaths(TestResponse $respons, array $jalurNilai): TestResponse
    {
        foreach ($jalurNilai as $jalur => $nilai) {
            $respons->assertJsonPath($jalur, $nilai);
        }

        return $respons;
    }

    /** @param array<string, mixed> $jalurNilai */
    protected function assertOkJsonPaths(TestResponse $respons, array $jalurNilai): TestResponse
    {
        return $this->assertJsonPaths($respons->assertOk(), $jalurNilai);
    }

    /** @param array<string, mixed> $jalurNilai */
    protected function assertStatusJsonPaths(TestResponse $respons, int $status, array $jalurNilai): TestResponse
    {
        return $this->assertJsonPaths($respons->assertStatus($status), $jalurNilai);
    }
}
