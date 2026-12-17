<?php

namespace Tests\Support;

use App\Services\Auth\SesiWeb;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Cookie;

/**
 * Helper bersama tes login web dan browser tepercaya: konstanta asal/agen,
 * pelonggaran batas laju, pra-login CSRF, cookie, pesan kode bot, pembuatan
 * pengguna berkredensial, dan asersi JSON berantai.
 *
 * Dipakai WebLoginTestCase dan WebBrowserTepercayaTestCase agar helper yang
 * sama tidak disalin di kedua basis tes.
 */
trait BantuanLoginWeb
{
    protected const ORIGIN = 'http://localhost';

    protected const UA = 'Mozilla/5.0 (X11; Linux x86_64; rv:132.0) Gecko/20100101 Firefox/132.0';

    protected const SANDI = 'Rahasia123x';

    protected const CHAT = 7012345678;

    /** Batas laju dilonggarkan di tes alur; tes batas laju memakai nilai bawaan config. */
    protected function longgarkanBatasLajuWeb(bool $longgarkanTantangan = false): void
    {
        config([
            'kredensial.web.throttle.per_ip_per_menit' => 1000,
            'kredensial.web.throttle.masuk_per_ip_per_menit' => 1000,
            'kredensial.web.throttle.masuk_per_ip_per_jam' => 1000,
            'kredensial.web.throttle.masuk_per_identitas' => 1000,
            'kredensial.web.throttle.kode_per_ip_per_menit' => 1000,
        ]);

        if ($longgarkanTantangan) {
            config(['kredensial.token.maks_tantangan' => 1000]);
        }
    }

    protected function praLoginWeb(): PraLoginWeb
    {
        $respons = $this->web('GET', '/api/v1/web/auth/csrf', ['ua' => self::UA, 'headers' => ['X-Sigap-Klien' => 'web']])->assertOk();
        $cookie = $this->cookie($respons, SesiWeb::namaCookie(SesiWeb::COOKIE_PRA));
        $this->assertNotNull($cookie);

        return new PraLoginWeb((string) $cookie->getValue(), (string) $respons->json('csrf'));
    }

    /** @return array<string, string> */
    protected function header(string $csrf): array
    {
        return ['Origin' => self::ORIGIN, 'X-Sigap-Klien' => 'web', 'X-CSRF-Token' => $csrf];
    }

    protected function cookie(TestResponse $respons, string $nama): ?Cookie
    {
        foreach ($respons->headers->getCookies() as $cookie) {
            if ($cookie->getName() === $nama) {
                return $cookie;
            }
        }

        return null;
    }

    /** @return list<HttpRequest> pesan kode MASUK WEB ke chat */
    protected function pesanKode(int $chat = self::CHAT): array
    {
        $pesan = $this->messagesTo($chat);
        $tersaring = $pesan->filter(fn (HttpRequest $permintaan) => str_contains((string) $permintaan['text'], 'Kode MASUK WEB SiGAP'));

        return $tersaring->values()->all();
    }

    protected function kodeWebTerakhir(int $chat = self::CHAT): string
    {
        $pesan = $this->pesanKode($chat);
        $this->assertNotEmpty($pesan, 'Bot tidak mengirim kode masuk web.');
        ['text' => $teks] = end($pesan);
        $this->assertSame(1, preg_match('/Kode MASUK WEB SiGAP: (\d{6})/', (string) $teks, $cocok));

        return $cocok[1];
    }

    protected function sesiAda(string $nilai): bool
    {
        return PersonalAccessToken::findToken($nilai) !== null;
    }

    /** Teks panggilan Telegram terakhir untuk metode ini (mis. editMessageText). */
    protected function teksPanggilanTelegramTerakhir(string $method): string
    {
        $terakhir = $this->panggilanTelegramTerakhir($method);

        return (string) ($terakhir['text'] ?? '');
    }

    /** callback_data tombol pada pesan kode MASUK WEB terakhir. */
    protected function dataTombolPesanKode(): string
    {
        $markup = $this->markupOf($this->pesanKode()[0]);

        return (string) $markup['inline_keyboard'][0][0]['callback_data'];
    }

    /** Ada pesan Telegram ke chat ini yang teksnya mengandung potongan ini. */
    protected function adaPesanTelegramMengandung(int $chat, string $potongan): bool
    {
        return $this->messagesTo($chat)->contains(
            fn (HttpRequest $permintaan) => str_contains((string) $permintaan['text'], $potongan),
        );
    }

    /**
     * Pesan Telegram terakhir ke chat ini yang teksnya mengandung potongan ini.
     */
    protected function pesanTelegramTerakhirMengandung(int $chat, string $potongan): ?HttpRequest
    {
        return $this->messagesTo($chat)->last(
            fn (HttpRequest $permintaan) => str_contains((string) $permintaan['text'], $potongan),
        );
    }

    /** Panggilan Telegram terakhir untuk metode ini. */
    protected function panggilanTelegramTerakhir(string $method): ?HttpRequest
    {
        return $this->telegramCalls($method)->last();
    }

    /** Semua jawaban callback yang terkirim berisi teks ini. */
    protected function semuaJawabanCallback(string $teks): bool
    {
        return $this->telegramCalls('answerCallbackQuery')->every(
            fn (HttpRequest $permintaan) => $permintaan['text'] === $teks,
        );
    }
}
