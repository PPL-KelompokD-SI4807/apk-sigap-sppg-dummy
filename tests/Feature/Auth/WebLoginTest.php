<?php

namespace Tests\Feature\Auth;

use App\Models\TantanganToken;
use App\Services\Auth\AuditAuth;
use App\Services\Auth\MasukWebService;
use App\Services\Auth\SesiService;
use App\Services\Auth\SesiWeb;
use App\Services\Auth\TokenSekaliPakaiService;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Cookie;

/** Login web: CSRF pra-login dan alur sandi lalu kode. Basis dan helper bersama: WebLoginTestCase. */
class WebLoginTest extends WebLoginTestCase
{
    public function test_csrf_menerbitkan_cookie_pra_login_host_dan_token_terikat(): void
    {
        $sebelum = time();
        $respons = $this->web('GET', '/api/v1/web/auth/csrf', ['ua' => self::UA, 'headers' => ['X-Sigap-Klien' => 'web']])->assertOk();
        $respons->assertJsonStructure(['csrf', 'berlaku_sampai']);
        $respons->assertHeader('Cache-Control', 'no-store, private');

        $this->assertStringContainsString('Cookie', (string) $respons->headers->get('Vary'));

        $cookie = $this->cookie($respons, '__Host-sigap_pra');
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        // Expires dibangun dari time() nyata (Symfony), bukan jam beku Carbon; getMaxAge() membaca time() lagi sehingga
        // berubah bila detik berganti. Periksa Expires terhadap rentang time() nyata sebelum/sesudah permintaan.
        $sesudah = time();
        $this->assertGreaterThanOrEqual($sebelum + 15 * 60, $cookie->getExpiresTime());
        $this->assertLessThanOrEqual($sesudah + 15 * 60, $cookie->getExpiresTime());
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{43}$/', (string) $cookie->getValue());
        $this->assertSame(SesiWeb::csrfPraLogin((string) $cookie->getValue()), $respons->json('csrf'));

        // Setiap panggilan = id pra-login baru.
        $praLoginA = $this->praLoginWeb();
        $praLoginB = $this->praLoginWeb();
        $this->assertNotSame($praLoginA->pra, $praLoginB->pra);
    }

    public function test_semua_rute_web_auth_wajib_header_klien_web(): void
    {
        $this->assertStatusJsonPaths($this->web('GET', '/api/v1/web/auth/csrf', ['ua' => self::UA]), 403, ['alasan' => 'csrf_ditolak']);
        $this->web('GET', '/api/v1/web/auth/csrf', ['ua' => self::UA, 'headers' => ['X-Sigap-Klien' => 'miniapp']])->assertForbidden();

        $praLogin = $this->praLoginWeb();
        $tanpaKlien = ['Origin' => self::ORIGIN, 'X-CSRF-Token' => $praLogin->csrf];

        $this->assertStatusJsonPaths($this->web('POST', '/api/v1/web/auth/masuk', ['ua' => self::UA, 'cookies' => $praLogin->cookie(), 'headers' => $tanpaKlien, 'body' => ['identitas' => 'siti.dapur', 'password' => self::SANDI]]), 403, [
            'alasan' => 'csrf_ditolak',
        ])->assertHeader('Cache-Control', 'no-store, private');
        $this->assertSame([], $this->pesanKode());
    }

    /** @return array<string, array{0: \Closure(string, string): array{0: array<string, string>, 1: array<string, string>}}> */
    public static function csrfPraLoginTidakSah(): array
    {
        $cookie = fn (string $pra) => [SesiWeb::namaCookie(SesiWeb::COOKIE_PRA) => $pra];
        $sah = fn (string $csrf) => ['Origin' => self::ORIGIN, 'X-Sigap-Klien' => 'web', 'X-CSRF-Token' => $csrf];

        return [
            'tanpa cookie pra-login' => [fn (string $pra, string $csrf) => [[], $sah($csrf)]],
            'cookie pra-login format salah' => [fn (string $pra, string $csrf) => [$cookie('pendek'), $sah(SesiWeb::csrfPraLogin('pendek'))]],
            'tanpa X-CSRF-Token' => [fn (string $pra, string $csrf) => [$cookie($pra), ['Origin' => self::ORIGIN, 'X-Sigap-Klien' => 'web']]],
            'X-CSRF-Token salah' => [fn (string $pra, string $csrf) => [$cookie($pra), $sah(str_repeat('a', 64))]],
            'CSRF milik pra-login lain' => [fn (string $pra, string $csrf) => [$cookie($pra), $sah(SesiWeb::csrfPraLogin(SesiWeb::idPraLoginBaru()))]],
            'CSRF sesi dipakai sebagai CSRF pra-login' => [fn (string $pra, string $csrf) => [$cookie($pra), $sah(SesiWeb::csrfSesi($pra))]],
            'tanpa Origin' => [fn (string $pra, string $csrf) => [$cookie($pra), ['X-Sigap-Klien' => 'web', 'X-CSRF-Token' => $csrf]]],
            'Origin asing' => [fn (string $pra, string $csrf) => [$cookie($pra), ['Origin' => 'https://jahat.example'] + $sah($csrf)]],
            'Origin null' => [fn (string $pra, string $csrf) => [$cookie($pra), ['Origin' => 'null'] + $sah($csrf)]],
        ];
    }

    /** @param \Closure(string, string): array{0: array<string, string>, 1: array<string, string>} $buat */
    #[DataProvider('csrfPraLoginTidakSah')]
    public function test_metode_pengubah_web_auth_wajib_csrf_pra_login(\Closure $buat): void
    {
        $praLogin = $this->praLoginWeb();
        [$cookies, $headers] = $buat($praLogin->pra, $praLogin->csrf);

        foreach (['/api/v1/web/auth/masuk', '/api/v1/web/auth/kode', '/api/v1/web/auth/kode/kirim-ulang'] as $uri) {
            $respons = $this->web('POST', $uri, ['ua' => self::UA, 'cookies' => $cookies, 'headers' => $headers, 'body' => ['identitas' => 'siti.dapur', 'password' => self::SANDI, 'tantangan_id' => (string) str()->ulid(), 'kode' => '123456']])
                ->assertForbidden();
            $respons->assertExactJson(['message' => 'Permintaan ditolak. Muat ulang halaman lalu coba lagi.', 'alasan' => 'csrf_ditolak']);
        }

        $this->assertSame([], $this->pesanKode());
        $this->assertSame(0, TantanganToken::query()->count());
    }

    public function test_bearer_atau_cookie_sesi_tidak_menggantikan_csrf_pra_login(): void
    {
        $bearer = $this->beriSesiPenuh($this->siti);
        $sesiWeb = app(SesiService::class)->terbitkanWeb($this->siti, 'Firefox')['cookie']->getValue();

        // Bearer Mini App sah tanpa CSRF pra-login -> tetap 403 (rute ini tidak memakai auth:sanctum).
        $this->web('POST', '/api/v1/web/auth/masuk', ['ua' => self::UA, 'headers' => ['Authorization' => 'Bearer '.$bearer, 'Origin' => self::ORIGIN, 'X-Sigap-Klien' => 'web'], 'body' => ['identitas' => 'siti.dapur', 'password' => self::SANDI]])
            ->assertForbidden();

        // Cookie sesi web + CSRF sesinya juga tidak berlaku sebagai CSRF pra-login.
        $this->web('POST', '/api/v1/web/auth/masuk', ['ua' => self::UA, 'cookies' => [SesiWeb::namaCookieSesi() => $sesiWeb], 'headers' => $this->header(SesiWeb::csrfSesi($sesiWeb)), 'body' => ['identitas' => 'siti.dapur', 'password' => self::SANDI]])
            ->assertForbidden();

        // Cookie pra-login tidak pernah menjadi sesi.
        $praLogin = $this->praLoginWeb();
        $this->web('GET', '/api/v1/auth/me', ['ua' => self::UA, 'cookies' => [SesiWeb::namaCookieSesi() => $praLogin->pra, ...$praLogin->cookie()], 'headers' => ['X-Sigap-Klien' => 'web']])->assertUnauthorized();

        $this->assertSame([], $this->pesanKode());
    }

    // ---------------------------------------------------------------- alur sukses + issue #76

    public function test_alur_sandi_lalu_kode_menerbitkan_cookie_sesi_tanpa_token_di_badan(): void
    {
        $praLogin = $this->praLoginWeb();

        $masuk = $this->assertOkJsonPaths($this->masuk($praLogin, 'siti.dapur', self::SANDI), [
            'langkah' => 'kode',
            'message' => 'Kode 6 digit telah dikirim ke Telegram Anda.',
            'tantangan.kedaluwarsa_pada' => now()->addMinutes(5)->toIso8601String(),
            'tantangan.kirim_ulang_tersedia_pada' => now()->addSeconds(60)->toIso8601String(),
            'tantangan.sisa_kirim_ulang' => 3,
            'tantangan.maks_kirim_ulang' => 3,
            'tantangan.maks_percobaan' => 5,
        ]);
        $this->assertNull($this->cookie($masuk, SesiWeb::namaCookieSesi()));

        $this->assertPesanKodeMasuk($masuk);

        $kode = $this->kodeWebTerakhir();
        $sebelum = time();
        $respons = $this->assertOkJsonPaths($this->kode($praLogin, (string) $masuk->json('tantangan.id'), $kode), [
            'langkah' => 'selesai',
            'jenis_sesi' => 'web',
            'user.id' => $this->siti->id,
            'user.username' => 'siti.dapur',
        ]);
        $respons->assertJsonMissingPath('token');
        $respons->assertJsonMissingPath('token_type');
        $respons->assertHeader('Cache-Control', 'no-store, private');

        $nilai = $this->assertCookieSesiAlur($respons, $sebelum);
        [, $rahasia] = explode('|', $nilai, 2);
        $badan = (string) $respons->getContent();
        $this->assertStringNotContainsString($nilai, $badan);
        $this->assertStringNotContainsString($rahasia, $badan);
        $this->assertArrayNotHasKey('token', (array) $respons->json());

        // S-21: cookie pra-login dihapus, CSRF baru terikat sesi (bukan CSRF pra-login).
        $praDihapus = $this->cookie($respons, '__Host-sigap_pra');
        $this->assertNotNull($praDihapus);
        $this->assertTrue($praDihapus->isCleared());
        $this->assertSame(SesiWeb::csrfSesi($nilai), $respons->json('csrf'));
        $this->assertNotSame($praLogin->csrf, $respons->json('csrf'));
        $this->assertSame(now()->addHours(12)->toIso8601String(), $respons->json('expires_at'));

        // Token: web, tanpa perangkat Mini App; cookie dipakai di jalur cookie R04-1.
        $token = PersonalAccessToken::findToken($nilai);
        $this->assertTrue(SesiService::tokenWeb($token));
        $this->assertSame('web:Firefox · Linux', $token->name);
        $this->assertNull($token->perangkat_tepercaya_id);
        $this->assertOkJsonPaths($this->web('GET', '/api/v1/auth/me', ['ua' => self::UA, 'cookies' => [SesiWeb::namaCookieSesi() => $nilai], 'headers' => ['X-Sigap-Klien' => 'web']]), [
            'user.id' => $this->siti->id,
            'csrf' => $respons->json('csrf'),
        ]);

        // Token web lewat Bearer -> 401 (penolakan silang R04-1).
        $this->web('GET', '/api/v1/auth/me', ['ua' => self::UA, 'headers' => ['Authorization' => 'Bearer '.$nilai]])->assertUnauthorized();

        // Notifikasi login + audit tanpa kode/token.
        $this->assertTrue($this->adaPesanTelegramMengandung(self::CHAT, 'Login web SiGAP SPPG berhasil dari Firefox · Linux'));
        $this->assertSame(1, $this->jumlahAudit(AuditAuth::WEB_MASUK_BERHASIL));
        $this->assertSame(1, $this->jumlahAudit(AuditAuth::WEB_KODE_DIKIRIM));
        $this->assertAuditTidakMemuat([$kode, $rahasia, self::SANDI, $praLogin->pra]);

        // Mini App tidak tersentuh.
        $this->assertSame(0, $this->siti->perangkatTepercaya()->count());
        $this->assertSame(0, (int) $this->siti->fresh()->failed_login_attempts);
    }

    public function test_masuk_dengan_no_telepon_dalam_format_lain(): void
    {
        $praLogin = $this->praLoginWeb();
        $tantangan = (string) $this->masuk($praLogin, '0812-0000-1111', self::SANDI)->assertOk()->json('tantangan.id');

        $this->kode($praLogin, $tantangan, $this->kodeWebTerakhir())->assertOk()->assertJsonPath('user.id', $this->siti->id);
    }

    public function test_kode_tersimpan_hanya_sebagai_hash_terikat_browser(): void
    {
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kode = $this->kodeWebTerakhir();

        $baris = DB::table('tantangan_tokens')->where('id', $id)->first();
        $this->assertSame(TantanganToken::TUJUAN_MASUK_WEB, $baris->tujuan);
        $this->assertNull($baris->personal_access_token_id);
        $this->assertNull($baris->payload);
        $this->assertSame(TokenSekaliPakaiService::hashKode($id, $kode), $baris->kode_hash);
        $this->assertSame(SesiWeb::hashPraLogin($praLogin->pra), $baris->device_hash);
        $this->assertStringNotContainsString($kode, (string) json_encode($baris));
        $this->assertStringNotContainsString($praLogin->pra, (string) json_encode($baris));
    }

    public function test_login_ulang_di_browser_yang_sama_mencabut_sesi_web_lama(): void
    {
        $lama = (string) $this->cookie($this->loginWeb()->assertOk(), SesiWeb::namaCookieSesi())->getValue();

        $praLogin = $this->praLoginWeb();
        $tantangan = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $this->kode($praLogin->denganCookie([SesiWeb::namaCookieSesi() => $lama]), $tantangan, $this->kodeWebTerakhir())->assertOk();

        $this->assertNull(PersonalAccessToken::findToken($lama));
        $this->assertSame(1, $this->siti->tokens()->where('name', 'like', 'web:%')->count());
    }

    // ---------------------------------------------------------------- anti-enumerasi (S-05)

    /** Pesan bot langkah kode: kode, label browser, domain resmi, tombol "Bukan saya", tidak dapat diteruskan. */
    private function assertPesanKodeMasuk(TestResponse $masuk): void
    {
        $pesan = $this->pesanKode();
        $this->assertCount(1, $pesan);
        ['text' => $teks, 'protect_content' => $terlindungi] = $pesan[0];
        $this->assertStringContainsString('Firefox · Linux', (string) $teks);
        $this->assertStringContainsString('http://localhost', (string) $teks);
        $this->assertStringContainsString('13-11-2026', (string) $teks);
        $this->assertSame('true', $terlindungi);
        $tombol = $this->markupOf($pesan[0])['inline_keyboard'][0][0];
        ['text' => $teksTombol, 'callback_data' => $dataTombol] = $tombol;
        $this->assertSame('Bukan saya', $teksTombol);
        $this->assertSame(MasukWebService::dataBukanSaya((string) $masuk->json('tantangan.id'), self::CHAT), $dataTombol);
        $this->assertLessThanOrEqual(64, strlen($dataTombol));
    }

    /** Cookie sesi `__Host-` (S-15); mengembalikan nilainya. */
    private function assertCookieSesiAlur(TestResponse $respons, int $sebelum): string
    {
        $sesi = $this->cookie($respons, '__Host-sigap_sesi');
        $this->assertNotNull($sesi);
        $this->assertTrue($sesi->isSecure() && $sesi->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $sesi->getSameSite());
        $this->assertSame('/', $sesi->getPath());
        $this->assertNull($sesi->getDomain());
        // Expires dibangun dari time() nyata (Symfony), bukan jam beku Carbon; getMaxAge() membaca time() lagi sehingga
        // berubah bila detik berganti. Periksa Expires terhadap rentang time() nyata sebelum/sesudah permintaan.
        $sesudah = time();
        $this->assertGreaterThanOrEqual($sebelum + 12 * 3600, $sesi->getExpiresTime());
        $this->assertLessThanOrEqual($sesudah + 12 * 3600, $sesi->getExpiresTime());

        return (string) $sesi->getValue();
    }
}
