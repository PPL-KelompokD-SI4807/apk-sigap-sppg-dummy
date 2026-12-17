<?php

namespace Tests\Support;

use App\Services\Auth\SesiWeb;

/**
 * Pasangan cookie pra-login dan token CSRF-nya untuk tes login web.
 *
 * Keduanya selalu berjalan bersama pada langkah masuk/kode/kirim-ulang, jadi
 * dikelompokkan agar helper tes tidak menerima parameter terpisah. Cookie
 * tambahan (mis. cookie sesi lama) dapat ditempel lewat denganCookie().
 */
final class PraLoginWeb
{
    public readonly string $pra;

    public readonly string $csrf;

    /** @var array<string, string> */
    private array $cookieTambahan = [];

    public function __construct(string $pra, string $csrf)
    {
        $this->pra = $pra;
        $this->csrf = $csrf;
    }

    /** @param array<string, string> $cookieTambahan */
    public function denganCookie(array $cookieTambahan): self
    {
        $baru = clone $this;
        $baru->cookieTambahan = $cookieTambahan;

        return $baru;
    }

    /** @return array<string, string> cookie pra-login beserta cookie tambahan */
    public function cookie(): array
    {
        return [SesiWeb::namaCookie(SesiWeb::COOKIE_PRA) => $this->pra] + $this->cookieTambahan;
    }

    /** @return array<string, string> header langkah login web dari origin tes */
    public function header(string $origin): array
    {
        return ['Origin' => $origin, 'X-Sigap-Klien' => 'web', 'X-CSRF-Token' => $this->csrf];
    }
}
