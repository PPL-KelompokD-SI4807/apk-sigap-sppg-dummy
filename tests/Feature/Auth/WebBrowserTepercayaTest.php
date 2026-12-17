<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\BrowserTepercaya;
use App\Services\Auth\AuditAuth;
use App\Services\Auth\BrowserTepercayaService;
use App\Services\Auth\SesiService;
use App\Services\Auth\SesiWeb;
use Illuminate\Support\Facades\DB;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use Symfony\Component\HttpFoundation\Cookie;

/** Browser tepercaya: ingat browser, lewati kode, dan kuota. Basis dan helper bersama: WebBrowserTepercayaTestCase. */
class WebBrowserTepercayaTest extends WebBrowserTepercayaTestCase
{
    public function test_ingat_browser_membuat_cookie_host_dan_validator_tersimpan_sha256(): void
    {
        $sebelum = time();
        $respons = $this->assertOkJsonPaths($this->loginKode($this->siti, true), [
            'langkah' => 'selesai',
            'browser_tepercaya.dipakai' => false,
            'browser_tepercaya.diingat' => true,
        ]);

        $cookie = $this->cookieTb($respons);
        $this->assertCookieBrowserTepercaya($cookie, $sebelum);
        $this->assertBarisBrowserTepercaya($respons, $cookie);
    }

    public function test_bawaan_mati_tanpa_ingat_browser_tidak_ada_baris_dan_cookie(): void
    {
        $respons = $this->loginKode($this->siti, false)->assertOk()->assertJsonPath('browser_tepercaya.diingat', false);

        $this->assertNull($this->cookieTb($respons));
        $this->assertSame(0, BrowserTepercaya::query()->count());
        $this->assertNull(PersonalAccessToken::findToken((string) $this->cookieSesi($respons)?->getValue())->browser_tepercaya_id);
    }

    // ---------------------------------------------------------------- melewati kode (S-08)

    public function test_browser_tepercaya_dengan_sandi_benar_melewati_kode_tanpa_menggeser_masa(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;
        $kodeAwal = count($this->pesanKode(self::CHAT));
        $baris = BrowserTepercaya::query()->sole();

        $this->travel(10)->days();
        $respons = $this->assertOkJsonPaths($this->masuk('siti.dapur', self::SANDI, ['tb' => $tbAwal]), [
            'langkah' => 'selesai',
            'jenis_sesi' => 'web',
            'browser_tepercaya.dipakai' => true,
        ])->assertJsonStructure(['csrf', 'expires_at', 'user' => ['id']]);

        $sesi = $this->assertSesiMelewatiKode($respons, $kodeAwal);
        $this->assertBarisTidakBergeser($baris, $sesi);

        $this->api('GET', '/api/v1/auth/me', $sesi)->assertOk();
        // Sesi lama dari browser ini (cookie sesi lama tidak dibawa di tes ini) tetap; kuota web mengurusnya.
        $this->assertTrue($this->sesiAda($sesiAwal));
    }

    public function test_notifikasi_login_tanpa_kode_memuat_tombol_bukan_saya_yang_mencabut_browser_ini(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;
        $baris = BrowserTepercaya::query()->sole();
        $sesi = (string) $this->cookieSesi($this->masuk('siti.dapur', self::SANDI, ['tb' => $tbAwal])->assertOk()->assertJsonPath('langkah', 'selesai'))?->getValue();

        $notif = $this->pesanTelegramTerakhirMengandung(self::CHAT, 'dari browser tepercaya (tanpa kode)');
        $this->assertNotNull($notif);
        $data = (string) $this->markupOf($notif)['inline_keyboard'][0][0]['callback_data'];

        $this->webhook([
            'update_id' => 4242,
            'callback_query' => [
                'id' => 'cb-r044',
                'from' => ['id' => self::CHAT, 'is_bot' => false, 'first_name' => 'Siti'],
                'message' => ['message_id' => 91, 'chat' => ['id' => self::CHAT, 'type' => 'private'], 'date' => time()],
                'data' => $data,
            ],
        ])->assertOk();

        $this->assertFalse($this->sesiAda($sesi));
        $this->assertFalse($this->sesiAda($sesiAwal));
        $this->assertSame(BrowserTepercayaService::ALASAN_BUKAN_SAYA, $baris->fresh()->alasan_cabut);
        $this->api('GET', '/api/v1/auth/me', $sesi)->assertUnauthorized();
    }

    public function test_sandi_salah_pada_browser_tepercaya_422_dan_dihitung_gagal(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;

        $this->assertStatusJsonPaths($this->masuk('siti.dapur', 'SalahSekali9', ['tb' => $tbAwal]), 422, [
            'alasan' => 'kredensial_salah',
            'message' => 'Identitas atau sandi salah.',
        ]);

        $this->assertSame(1, (int) DB::table('users')->where('id', $this->siti->id)->value('web_gagal_login'));
        $this->assertSame(1, PersonalAccessToken::query()->where('name', 'like', 'web:%')->count());
    }

    public function test_pencurian_cookie_tidak_melewati_sandi_dan_tetap_terkunci(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;
        $sebelum = PersonalAccessToken::query()->count();

        // Cookie saja tidak membuka API apa pun.
        $this->web('GET', '/api/v1/auth/me', ['ua' => self::UA, 'cookies' => $this->tb($tbAwal), 'headers' => ['X-Sigap-Klien' => 'web']])->assertUnauthorized();

        // Penebak sandi dengan cookie curian: 5 gagal -> kanal web terkunci.
        foreach (range(1, 5) as $i) {
            $this->masuk('siti.dapur', 'Tebakan'.$i.'xx', ['tb' => $tbAwal])->assertStatus(422);
        }

        // Terkunci: bahkan sandi benar tidak menerbitkan sesi. Jawabannya ember seragam kredensial salah, jadi
        // pemegang cookie curian pun tidak diberi tahu bahwa kanal web akun ini sedang terkunci.
        $kode = count($this->pesanKode(self::CHAT));
        $this->assertStatusJsonPaths($this->masuk('siti.dapur', self::SANDI, ['tb' => $tbAwal]), 422, [
            'alasan' => 'kredensial_salah',
            'message' => 'Identitas atau sandi salah.',
        ])->assertJsonMissingPath('terkunci_sampai');
        $this->assertCount($kode, $this->pesanKode(self::CHAT));
        $this->assertSame($sebelum, PersonalAccessToken::query()->count());
        $this->assertTrue($this->auditAda(AuditAuth::WEB_TERKUNCI));

        // Cookie yang dirusak (validator salah) tidak berlaku dan dihapus dari browser.
        [$selektorRusak] = explode('.', $tbAwal);
        $this->travel(2)->hours();
        $respons = $this->masuk('siti.dapur', self::SANDI, ['tb' => $selektorRusak.'.'.str_repeat('A', 43)])->assertOk()->assertJsonPath('langkah', 'kode');
        $this->assertSame(0, $this->cookieTb($respons)?->getMaxAge() ?? -1);
    }

    public function test_cookie_milik_akun_a_untuk_akun_b_tetap_langkah_kode(): void
    {
        $siti = $this->ingat();
        ['tb' => $tbSiti, 'sesi' => $sesiSiti] = $siti;

        $respons = $this->masuk('budi.dapur', self::SANDI, ['tb' => $tbSiti])->assertOk()->assertJsonPath('langkah', 'kode');
        $this->assertNull($this->cookieTb($respons), 'Cookie milik A tidak dihapus (tidak membedakan pemilik).');
        $this->assertCount(1, $this->pesanKode(self::CHAT_BUDI));
        $this->assertNull(BrowserTepercaya::query()->sole()->dicabut_at);

        // Sandi salah untuk akun B dengan cookie A: ember seragam yang sama seperti tanpa cookie sama sekali.
        $this->masuk('budi.dapur', 'SalahSekali9', ['tb' => $tbSiti])->assertStatus(422)
            ->assertJsonPath('alasan', 'kredensial_salah');
    }

    public function test_lewat_30_hari_kembali_ke_langkah_kode_dan_cookie_dihapus(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;

        $this->travel(30)->days();
        $this->travel(1)->minutes();
        $respons = $this->masuk('siti.dapur', self::SANDI, ['tb' => $tbAwal])->assertOk()->assertJsonPath('langkah', 'kode');

        $this->assertSame(0, $this->cookieTb($respons)?->getMaxAge());
        $this->assertCount(2, $this->pesanKode(self::CHAT));
    }

    public function test_ingat_lagi_mengganti_browser_lama_yang_sama(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;
        $lama = BrowserTepercaya::query()->sole();

        // Browser yang sama ingat ulang lewat jalur kode (cookie tb hanya dibawa di langkah kode): baris lama dicabut
        // `diganti` beserta sesi turunannya.
        $this->travel(1)->days();
        $praLogin = $this->praLoginWeb();
        $tantangan = (string) $this->masuk('siti.dapur', self::SANDI, ['praLogin' => $praLogin])->assertJsonPath('langkah', 'kode')->json('tantangan.id');
        $respons = $this->web('POST', '/api/v1/web/auth/kode', ['ua' => self::UA, 'cookies' => $praLogin->cookie() + $this->tb($tbAwal), 'headers' => $praLogin->header(self::ORIGIN), 'body' => [
            'tantangan_id' => $tantangan, 'kode' => $this->kodeWebTerakhir(self::CHAT), 'ingat_browser' => true,
        ]])->assertOk();
        $this->assertFalse($this->sesiAda($sesiAwal));

        $this->assertSame(BrowserTepercayaService::ALASAN_DIGANTI, $lama->refresh()->alasan_cabut);
        $this->assertNotSame($tbAwal, $this->cookieTb($respons)?->getValue());
        $this->assertSame(1, BrowserTepercaya::query()->aktif()->count());
    }

    // ---------------------------------------------------------------- Admin (S-10, Q1)

    public function test_admin_ingat_browser_diabaikan_tanpa_baris_dan_cookie(): void
    {
        $respons = $this->assertOkJsonPaths($this->loginKode($this->admin, true), [
            'browser_tepercaya.diingat' => false,
            'browser_tepercaya.alasan' => 'admin_selalu_kode',
        ]);

        $this->assertNull($this->cookieTb($respons));
        $this->assertSame(0, BrowserTepercaya::query()->count());

        // Sesi web Admin selalu terkena idle 12 jam.
        $sesi = PersonalAccessToken::findToken((string) $this->cookieSesi($respons)?->getValue());
        $this->assertNull($sesi->browser_tepercaya_id);
        $this->assertTrue($sesi->expires_at->lte(now()->addHours(12)));

        $this->expectException(\DomainException::class);
        app(BrowserTepercayaService::class)->buat($this->admin, 'Firefox');
    }

    public function test_pengguna_menjadi_admin_browser_dicabut_dan_kode_tetap_diminta(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;

        $this->siti->forceFill(['role' => Role::Admin, 'sppg_id' => null])->save();

        $this->assertSame('hak_akses_berubah', BrowserTepercaya::query()->sole()->alasan_cabut);
        $this->assertFalse($this->sesiAda($sesiAwal));

        $this->masuk('siti.dapur', self::SANDI, ['tb' => $tbAwal])->assertOk()->assertJsonPath('langkah', 'kode');
    }

    public function test_baris_browser_milik_admin_tidak_pernah_berlaku_fail_closed(): void
    {
        // Baris tidak wajar (dibuat langsung, tidak lewat service) milik Admin: tetap tidak melewati kode.
        $nilai = $this->barisLangsung($this->admin);

        $respons = $this->masuk('admin.pusat', self::SANDI, ['tb' => $nilai])->assertOk()->assertJsonPath('langkah', 'kode');
        $this->assertSame(BrowserTepercayaService::ALASAN_ADMIN, BrowserTepercaya::query()->sole()->alasan_cabut);
        $this->assertSame(0, $this->cookieTb($respons)?->getMaxAge());
    }

    public function test_kuota_maks_5_browser_ke_6_mencabut_tertua_dan_tidak_menyentuh_kuota_sesi(): void
    {
        $layanan = app(BrowserTepercayaService::class);
        $mini = $this->beriSesiPenuh($this->siti, 'perangkat-1-aaaaaaaaaaaaaaaaaaaaaaaa');
        $idBrowser = [];

        foreach (range(1, 6) as $i) {
            $idBrowser[$i] = (int) $layanan->buat($this->siti, 'Browser '.$i)['browser']->getKey();
            $this->travel(1)->minutes();
        }

        $this->assertSame(5, $this->siti->browserTepercaya()->aktif()->count());
        $this->assertSame(BrowserTepercayaService::ALASAN_BATAS, BrowserTepercaya::query()->find($idBrowser[1])->alasan_cabut);
        $this->assertTrue($this->sesiAda($mini), 'Kuota browser tepercaya tidak mencabut sesi Mini App.');

        // Kuota sesi web (3) tidak mencabut browser tepercaya.
        $sesi = [];
        foreach (range(2, 6) as $i) {
            $sesi[$i] = app(SesiService::class)->terbitkanWeb($this->siti, 'B', BrowserTepercaya::query()->find($idBrowser[$i]))['cookie']->getValue();
            $this->travel(1)->minutes();
        }

        $this->assertSame(3, PersonalAccessToken::query()->where('name', 'like', 'web:%')->count());
        $this->assertSame(5, $this->siti->browserTepercaya()->aktif()->count());
    }

    // ---------------------------------------------------------------- masa sesi turunan (S-12, S-22, Q3)

    private function assertCookieBrowserTepercaya(?Cookie $cookie, int $sebelum): void
    {
        $this->assertNotNull($cookie);
        $this->assertTrue($cookie->isSecure());
        $this->assertTrue($cookie->isHttpOnly());
        $this->assertSame(Cookie::SAMESITE_STRICT, $cookie->getSameSite());
        $this->assertSame('/', $cookie->getPath());
        $this->assertNull($cookie->getDomain());
        // Expires dibangun dari time() nyata (Symfony), bukan jam beku Carbon; getMaxAge() membaca time() lagi sehingga
        // berubah bila detik berganti. Periksa Expires terhadap rentang time() nyata sebelum/sesudah permintaan.
        $sesudah = time();
        $this->assertGreaterThanOrEqual($sebelum + 30 * 86400, $cookie->getExpiresTime());
        $this->assertLessThanOrEqual($sesudah + 30 * 86400, $cookie->getExpiresTime());
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9_-]{22}\.[A-Za-z0-9_-]{43}$/', (string) $cookie->getValue());
    }

    private function assertBarisBrowserTepercaya(TestResponse $respons, ?Cookie $cookie): void
    {
        [$selektor, $validator] = explode('.', (string) $cookie?->getValue());
        $baris = BrowserTepercaya::query()->sole();
        $this->assertSame($this->siti->id, $baris->user_id);
        $this->assertSame($selektor, $baris->selektor);
        $this->assertSame(hash('sha256', $validator), $baris->validator_hash);
        $this->assertSame('2026-12-13 08:00:00', $baris->berlaku_sampai->format('Y-m-d H:i:s'));
        $this->assertSame('Firefox · Linux', $baris->label);
        $this->assertSame($respons->json('browser_tepercaya.berlaku_sampai'), $baris->berlaku_sampai->toIso8601String());

        // Sesi login ini menjadi sesi turunan browser tepercaya.
        $sesi = PersonalAccessToken::findToken((string) $this->cookieSesi($respons)?->getValue());
        $this->assertSame($baris->id, (int) $sesi->browser_tepercaya_id);

        // Nilai cookie/validator tidak pernah ada di respons JSON atau audit.
        $this->assertStringNotContainsString($validator, (string) $respons->getContent());
        $this->assertStringNotContainsString($selektor, (string) $respons->getContent());
        $semuaAudit = $this->semuaAuditJson();
        $this->assertStringNotContainsString($validator, $semuaAudit);
        $this->assertStringNotContainsString($selektor, $semuaAudit);
        $this->assertTrue($this->auditAda(AuditAuth::WEB_BROWSER_DIBUAT));
    }

    /** Sesi hasil melewati kode; mengembalikan nilai cookie sesinya. */
    private function assertSesiMelewatiKode(TestResponse $respons, int $kodeAwal): string
    {
        $this->assertCount($kodeAwal, $this->pesanKode(self::CHAT), 'Tidak ada kode yang dikirim.');
        $sesi = (string) $this->cookieSesi($respons)?->getValue();
        $this->assertNotSame('', $sesi);
        $this->assertNotNull($this->cookie($respons, '__Host-sigap_pra'), 'Cookie pra-login dihapus (Max-Age=0).');
        $this->assertSame(SesiWeb::csrfSesi($sesi), $respons->json('csrf'));
        $this->assertStringNotContainsString($sesi, (string) $respons->getContent());

        return $sesi;
    }

    private function assertBarisTidakBergeser(BrowserTepercaya $baris, string $sesi): void
    {
        $baris->refresh();
        $this->assertSame('2026-12-13 08:00:00', $baris->berlaku_sampai->format('Y-m-d H:i:s'), 'berlaku_sampai tidak bergeser saat dipakai.');
        $this->assertSame('2026-11-23 08:00:00', $baris->terakhir_dipakai_at->format('Y-m-d H:i:s'));
        $this->assertSame($baris->id, (int) PersonalAccessToken::findToken($sesi)->browser_tepercaya_id);
        $this->assertTrue($this->auditAda(AuditAuth::WEB_BROWSER_DIPAKAI));
        $this->assertTrue($this->adaAuditDenganNilai(AuditAuth::WEB_MASUK_BERHASIL, 'jalur', 'browser_tepercaya'));
        $this->assertTrue($this->adaPesanTelegramMengandung(self::CHAT, 'browser tepercaya'));
    }
}
