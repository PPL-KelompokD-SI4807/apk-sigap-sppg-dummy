<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\BrowserTepercaya;
use App\Services\Auth\AuditAuth;
use App\Services\Auth\BrowserTepercayaService;
use App\Services\Auth\KredensialService;
use App\Services\Auth\SesiService;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Laravel\Sanctum\PersonalAccessToken;
use PHPUnit\Framework\Attributes\DataProvider;

/** Browser tepercaya: pencabutan, sesi turunan, dan audit. Basis dan helper bersama: WebBrowserTepercayaTestCase. */
class WebBrowserTepercayaCabutTest extends WebBrowserTepercayaTestCase
{
    public function test_sesi_turunan_bebas_idle_12_jam_tetapi_tidak_melewati_berlaku_sampai_browser(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;
        $token = PersonalAccessToken::findToken($sesiAwal);
        $this->assertSame('2026-12-13 08:00:00', $token->expires_at->format('Y-m-d H:i:s'), 'expires_at dijepit ke berlaku_sampai browser (bukan +12 jam).');

        // 20 jam tidak dipakai: sesi biasa sudah mati, sesi browser tepercaya tetap hidup.
        $this->travel(20)->hours();
        $this->api('GET', '/api/v1/auth/me', $sesiAwal)->assertOk();
        $this->api('GET', '/api/v1/auth/sesi', $sesiAwal)->assertOk()->assertJsonPath('data.0.browser_tepercaya_id', BrowserTepercaya::query()->sole()->id);

        // Dipakai terus hingga lewat berlaku_sampai browser -> berakhir, walau 90 hari sliding belum habis.
        foreach (range(1, 5) as $i) {
            $this->travel(5)->days();
            $this->api('GET', '/api/v1/auth/me', $sesiAwal)->assertOk();
        }
        $this->assertTrue(PersonalAccessToken::findToken($sesiAwal)->expires_at->lte(Carbon::parse('2026-12-13 08:00:00')));

        $this->travelTo(Carbon::parse('2026-12-13 08:00:01'));
        $this->api('GET', '/api/v1/auth/me', $sesiAwal)->assertUnauthorized();
        $this->assertFalse($this->sesiAda($sesiAwal));
    }

    public function test_browser_dicabut_langsung_membuat_sesi_turunan_401_fail_closed(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;

        // Hanya baris browser yang ditandai dicabut (token sengaja tidak dihapus): validasi tetap menolak.
        BrowserTepercaya::query()->update(['dicabut_at' => now()]);
        $this->api('GET', '/api/v1/auth/me', $sesiAwal)->assertUnauthorized();
    }

    public function test_logout_web_tidak_mencabut_browser_tepercaya(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;

        $this->api('POST', '/api/v1/auth/logout', $sesiAwal)->assertOk();
        $this->assertFalse($this->sesiAda($sesiAwal));
        $this->assertNull(BrowserTepercaya::query()->sole()->dicabut_at);
        $this->assertSame('web', $this->jenisAuditSatu(AuditAuth::LOGOUT));

        $this->masuk('siti.dapur', self::SANDI, ['tb' => $tbAwal])->assertOk()->assertJsonPath('langkah', 'selesai');
    }

    // ---------------------------------------------------------------- pencabutan otomatis (S-09)

    /** @return array<string, array{0: string, 1: string}> */
    public static function pemicuPencabutan(): array
    {
        return [
            'peran berubah' => ['peran', 'hak_akses_berubah'],
            'status nonaktif' => ['nonaktif', 'hak_akses_berubah'],
            'sppg berubah' => ['sppg', 'hak_akses_berubah'],
            'telegram_id berubah' => ['telegram', 'hak_akses_berubah'],
            'password direset admin' => ['reset', 'password_direset'],
            'admin mencabut semua sesi' => ['admin_cabut', 'dicabut_admin'],
            'akun dihapus' => ['hapus', 'akun_dihapus'],
            'akun dipulihkan' => ['pulihkan', 'akun_dipulihkan'],
        ];
    }

    #[DataProvider('pemicuPencabutan')]
    public function test_pencabutan_otomatis_mencabut_browser_dan_sesi_turunan(string $pemicu, string $alasan): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;

        match ($pemicu) {
            'peran' => $this->siti->forceFill(['role' => Role::AhliGizi])->save(),
            'nonaktif' => $this->siti->forceFill(['is_active' => false])->save(),
            'sppg' => $this->siti->forceFill(['sppg_id' => $this->createSppg('SPPG Lain')])->save(),
            'telegram' => $this->siti->forceFill(['telegram_id' => 7099999999])->save(),
            'reset' => app(KredensialService::class)->resetPassword($this->siti, $this->admin),
            'admin_cabut' => app(KredensialService::class)->cabutSesiOlehAdmin($this->admin, $this->siti),
            'hapus' => $this->siti->delete(),
            'pulihkan' => $this->pulihkan(),
        };

        $baris = BrowserTepercaya::query()->sole();
        $this->assertNotNull($baris->dicabut_at);
        $this->assertSame($alasan, $baris->alasan_cabut);
        $this->assertFalse($this->sesiAda($sesiAwal));
        $this->assertTrue($this->adaAuditDenganNilai(AuditAuth::WEB_BROWSER_DICABUT, 'pemicu', $alasan));
    }

    public function test_ubah_password_dari_browser_tepercaya_mencabut_semua_browser_sesi_ini_tetap_sebagai_sesi_biasa(): void
    {
        $lain = $this->ingat();
        ['tb' => $tbLain, 'sesi' => $sesiLain] = $lain;
        $this->travel(1)->minutes();
        $ini = $this->ingat();
        ['tb' => $tbIni, 'sesi' => $sesiIni] = $ini;

        $idSesi = (int) PersonalAccessToken::findToken($sesiIni)->getKey();
        $respons = $this->api('PUT', '/api/v1/auth/password', $sesiIni, ['body' => ['password_lama' => self::SANDI, 'password' => 'SandiBaru456y', 'password_confirmation' => 'SandiBaru456y']])->assertOk();

        $this->assertSame(0, BrowserTepercaya::query()->aktif()->count());
        $alasanCabut = BrowserTepercaya::query()->pluck('alasan_cabut')->unique();
        $alasanCabut = $alasanCabut->values();
        $this->assertSame(['password_diubah'], $alasanCabut->all());
        $this->assertFalse($this->sesiAda($sesiLain));

        // Sesi yang mengubah sandi tetap (baris sama; cookie dirotasi R04-4), tetapi tidak lagi turunan browser
        // tepercaya (kembali terkena idle 12 jam).
        $baru = (string) $this->cookieSesi($respons)?->getValue();
        $this->assertFalse($this->sesiAda($sesiIni));
        $token = PersonalAccessToken::findToken($baru);
        $this->assertNotNull($token);
        $this->assertSame($idSesi, (int) $token->getKey());
        $this->assertNull($token->browser_tepercaya_id);
        $this->api('GET', '/api/v1/auth/me', $baru)->assertOk();
        $this->travel(13)->hours();
        $this->api('GET', '/api/v1/auth/me', $baru)->assertUnauthorized();
    }

    public function test_keluar_semua_mencabut_browser_tepercaya(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;

        $this->api('POST', '/api/v1/auth/keluar-semua', $sesiAwal)->assertOk();

        $this->assertSame('keluar_semua', BrowserTepercaya::query()->sole()->alasan_cabut);
        $this->masuk('siti.dapur', self::SANDI, ['tb' => $tbAwal])->assertOk()->assertJsonPath('langkah', 'kode');
    }

    public function test_perintah_bersih_harian_menandai_browser_kedaluwarsa(): void
    {
        $awal = $this->ingat();
        ['tb' => $tbAwal, 'sesi' => $sesiAwal] = $awal;
        $this->travel(31)->days();

        $this->artisan('sigap:bersihkan-browser-tepercaya')->assertSuccessful();

        $this->assertSame(BrowserTepercayaService::ALASAN_KEDALUWARSA, BrowserTepercaya::query()->sole()->alasan_cabut);
        $this->assertFalse($this->sesiAda($sesiAwal));
        $this->artisan('sigap:bersihkan-browser-tepercaya')->expectsOutputToContain('0')->assertSuccessful();
    }

    // ---------------------------------------------------------------- daftar + cabut satu

    public function test_daftar_dan_cabut_satu_browser_milik_sendiri(): void
    {
        $lain = $this->ingat();
        ['tb' => $tbLain, 'sesi' => $sesiLain] = $lain;
        $this->travel(1)->minutes();
        $ini = $this->ingat();
        ['tb' => $tbIni, 'sesi' => $sesiIni] = $ini;

        $respons = $this->assertOkJsonPaths($this->api('GET', '/api/v1/auth/browser-tepercaya', $sesiIni), [
            'meta.kuota' => 5,
            'meta.masa_hari' => 30,
        ])->assertJsonCount(2, 'data');
        [$idLain, $idIni] = $this->assertDaftarBrowser($respons, $tbIni);

        // Milik akun lain -> 404 (IDOR).
        $budi = $this->ingat($this->budi);
        ['tb' => $tbBudi, 'sesi' => $sesiBudi] = $budi;
        $this->api('DELETE', '/api/v1/auth/browser-tepercaya/'.$idLain, $sesiBudi)->assertNotFound();
        $this->assertNull(BrowserTepercaya::query()->find($idLain)->dicabut_at);

        // Cabut browser lain: sesi turunannya ikut dicabut, sesi ini tetap.
        $this->api('DELETE', '/api/v1/auth/browser-tepercaya/'.$idLain, $sesiIni)->assertOk()->assertJsonPath('browser_ini', false);
        $this->assertSame(BrowserTepercayaService::ALASAN_DICABUT_PENGGUNA, BrowserTepercaya::query()->find($idLain)->alasan_cabut);
        $this->assertFalse($this->sesiAda($sesiLain));
        $this->assertTrue($this->sesiAda($sesiIni));
        $this->api('DELETE', '/api/v1/auth/browser-tepercaya/'.$idLain, $sesiIni)->assertNotFound();

        // Cabut browser ini: sesi ini berakhir, cookie sesi + cookie tb dihapus.
        $respons = $this->api('DELETE', '/api/v1/auth/browser-tepercaya/'.$idIni, $sesiIni)->assertOk()->assertJsonPath('browser_ini', true);
        $this->assertSame(0, $this->cookieTb($respons)?->getMaxAge());
        $this->assertSame(0, $this->cookieSesi($respons)?->getMaxAge());
        $this->assertFalse($this->sesiAda($sesiIni));
    }

    public function test_rute_browser_tepercaya_wajib_login(): void
    {
        $this->getJson('/api/v1/auth/browser-tepercaya')->assertUnauthorized();
        $this->deleteJson('/api/v1/auth/browser-tepercaya/1')->assertUnauthorized();
    }

    // ---------------------------------------------------------------- issue #79 + #78

    public function test_invarian_jenis_sesi_nama_web_jika_dan_hanya_jika_ability_klien_web(): void
    {
        $web = app(SesiService::class)->terbitkanWeb($this->siti, 'Firefox')['cookie']->getValue();
        $mini = $this->beriSesiPenuh($this->siti, 'perangkat-1-aaaaaaaaaaaaaaaaaaaaaaaa');
        $this->ingat();

        foreach (PersonalAccessToken::query()->where(fn ($kueri) => SesiService::hanyaSesiLogin($kueri))->get() as $token) {
            $this->assertTrue(SesiService::jenisKonsisten($token), "Token {$token->name} melanggar invarian jenis.");
            $this->assertSame(str_starts_with($token->name, 'web:') ? 'web' : 'miniapp', SesiService::jenis($token));
        }

        // Token yang melanggar invarian ditolak di kedua jalur (fail closed).
        $tokenWeb = PersonalAccessToken::findToken($web);
        $tokenWeb->forceFill(['name' => 'sesi:palsu'])->save();
        $this->api('GET', '/api/v1/auth/me', $web)->assertUnauthorized();

        $tokenMini = PersonalAccessToken::findToken($mini);
        $tokenMini->forceFill(['name' => 'web:palsu'])->save();
        $this->app['auth']->forgetGuards();
        $this->withToken($mini)->getJson('/api/v1/auth/me')->assertUnauthorized();
    }

    public function test_audit_sesi_mencatat_jenis(): void
    {
        $sesiWebA = app(SesiService::class)->terbitkanWeb($this->siti, 'Firefox')['cookie']->getValue();
        $sesiWebB = app(SesiService::class)->terbitkanWeb($this->siti, 'Chrome')['cookie']->getValue();
        $mini = $this->beriSesiPenuh($this->siti, 'perangkat-1-aaaaaaaaaaaaaaaaaaaaaaaa');

        $this->api('DELETE', '/api/v1/auth/sesi/'.PersonalAccessToken::findToken($sesiWebA)->id, $sesiWebB)->assertOk();
        $this->assertSame('web', $this->jenisAuditSatu(AuditAuth::SESI_DICABUT));

        $this->travel(1)->days();
        $this->app['auth']->forgetGuards();
        $this->withToken($mini)->getJson('/api/v1/auth/me')->assertOk();
        $this->assertSame('miniapp', $this->jenisAuditTerakhir(AuditAuth::SESI_DIPERPANJANG));
    }

    public function test_audit_sumber_dan_jenis_pencabutan_sesi(): void
    {
        $sesi = app(SesiService::class);
        $web = $sesi->terbitkanWeb($this->siti, 'Firefox')['cookie']->getValue();
        $mini = $this->beriSesiPenuh($this->siti, 'perangkat-1-aaaaaaaaaaaaaaaaaaaaaaaa');

        $tokenMini = PersonalAccessToken::findToken($mini);
        $this->assertSame('miniapp', SesiService::jenis($tokenMini));

        $this->api('POST', '/api/v1/auth/keluar-semua', $web)->assertOk();
        $logKeluar = $this->auditTerakhir(AuditAuth::KELUAR_SEMUA);
        $this->assertSame('web', $logKeluar->sumber);
        $this->assertSame(['web' => 1, 'miniapp' => 1], $logKeluar->new_values['jenis']);

        $this->assertSame('sistem', AuditAuth::sumberDariRequest(null));
    }

    /**
     * Isi daftar browser tepercaya; mengembalikan id browser lain dan browser ini.
     *
     * @return array{0: int, 1: int}
     */
    private function assertDaftarBrowser(TestResponse $respons, string $tbIni): array
    {
        $this->assertSame(['id', 'label', 'diverifikasi_pada', 'berlaku_sampai', 'terakhir_dipakai_pada', 'browser_ini'], array_keys($respons->json('data.0')));
        $daftar = collect($respons->json('data'));
        $this->assertSame(1, $daftar->where('browser_ini', true)->count());
        $this->assertStringNotContainsString(explode('.', $tbIni)[0], (string) $respons->getContent());
        ['id' => $idLain] = $daftar->firstWhere('browser_ini', false);
        ['id' => $idIni] = $daftar->firstWhere('browser_ini', true);

        return [(int) $idLain, (int) $idIni];
    }
}
