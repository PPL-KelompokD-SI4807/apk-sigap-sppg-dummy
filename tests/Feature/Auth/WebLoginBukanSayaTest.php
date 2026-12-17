<?php

namespace Tests\Feature\Auth;

use App\Models\TantanganToken;
use App\Services\Auth\AuditAuth;
use App\Services\Auth\BrowserTepercayaService;
use App\Services\Auth\MasukWebService;
use App\Services\Auth\SesiService;
use App\Services\Auth\SesiWeb;
use App\Services\Telegram\Bot\BotCallbackHandler;
use App\Support\LabelBrowser;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;

/** Login web: tombol bukan saya dan notifikasi login sukses. Basis dan helper bersama: WebLoginTestCase. */
class WebLoginBukanSayaTest extends WebLoginTestCase
{
    public function test_bukan_saya_membatalkan_tantangan_tanpa_mengunci_akun(): void
    {
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kode = $this->kodeWebTerakhir();
        $data = $this->dataTombolPesanKode();

        $this->webhook($this->klik($data))->assertOk();

        $this->assertNotNull(TantanganToken::query()->find($id)->hangus_pada);
        $this->assertSame(1, $this->jumlahAudit(AuditAuth::WEB_BUKAN_SAYA));
        $edit = $this->panggilanTelegramTerakhir('editMessageText');
        $this->assertSame(BotCallbackHandler::BUKAN_SAYA_DIBATALKAN, $edit['text']);
        $this->assertStringNotContainsString($kode, (string) $edit['text']);

        $this->kode($praLogin, $id, $kode)->assertStatus(422);

        // Akun tidak dikunci (kanal web dan Mini App).
        $segar = $this->siti->fresh();
        $this->assertNull($segar->web_terkunci_sampai);
        $this->assertNull($segar->locked_until);
        $this->loginWeb()->assertOk();
    }

    public function test_bukan_saya_dari_akun_telegram_lain_atau_data_palsu_ditolak(): void
    {
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $lain = $this->buatPenggunaKredensial('budi.gizi', ['sppg_id' => $this->siti->sppg_id, 'telegram_id' => 7000000009]);

        // Data sah milik Siti diteruskan oleh akun lain -> MAC tidak cocok.
        $this->webhook($this->klik(MasukWebService::dataBukanSaya($id, self::CHAT), (int) $lain->telegram_id))->assertOk();
        // Data dibuat untuk akun lain atas tantangan Siti -> bukan pemilik.
        $this->webhook($this->klik(MasukWebService::dataBukanSaya($id, (int) $lain->telegram_id), (int) $lain->telegram_id))->assertOk();
        // MAC palsu.
        $this->webhook($this->klik('w1.'.$id.'.AAAAAAAA'))->assertOk();

        $this->assertNull(TantanganToken::query()->find($id)->hangus_pada);
        $this->assertSame(0, $this->jumlahAudit(AuditAuth::WEB_BUKAN_SAYA));
        $this->assertTrue($this->semuaJawabanCallback(BotCallbackHandler::TIDAK_BERLAKU));
        $this->kode($praLogin, $id, $this->kodeWebTerakhir())->assertOk();
    }

    // ---------------------------------------------------------------- R04-4 (#88) "Bukan saya" mencabut akses web

    public function test_bukan_saya_setelah_kode_dipakai_mencabut_semua_sesi_web_sekali_saja(): void
    {
        $sesiA = $this->nilaiCookieSesi($this->loginWeb()->assertOk());
        $miniApp = $this->beriSesiPenuh($this->siti);
        $data = $this->dataTombolPesanKode();

        $this->webhook($this->klik($data))->assertOk();

        $edit = $this->panggilanTelegramTerakhir('editMessageText');
        $this->assertSame(BotCallbackHandler::BUKAN_SAYA_SESI_DICABUT, $edit['text']);
        $this->assertStringContainsString('/password', (string) json_encode($this->markupOf($edit)));
        $this->assertFalse($this->sesiAda($sesiA));
        $this->assertTrue($this->sesiAda($miniApp), 'Sesi Mini App tidak boleh ikut dicabut.');
        $audit = $this->auditSatu(AuditAuth::WEB_BUKAN_SAYA);
        ['status' => $statusAudit, 'sesi_web_dicabut' => $sesiDicabut] = $audit->new_values;
        $this->assertSame('sesi_dicabut', $statusAudit);
        $this->assertSame(1, $sesiDicabut);

        // Tombol yang sama ditekan lagi setelah login baru: tidak mencabut lagi (sekali pakai).
        $sesiB = $this->nilaiCookieSesi($this->loginWeb()->assertOk());
        $this->webhook($this->klik($data))->assertOk();

        $this->assertSame(BotCallbackHandler::BUKAN_SAYA_SUDAH_DIPAKAI, $this->teksPanggilanTelegramTerakhir('editMessageText'));
        $this->assertTrue($this->sesiAda($sesiB));
    }

    public function test_bukan_saya_pesan_kode_lewat_jendela_tidak_mencabut_sesi(): void
    {
        $this->loginWeb()->assertOk();
        $data = $this->dataTombolPesanKode();
        $this->travel(MasukWebService::jamBukanSaya() + 1)->hours();
        $miniApp = $this->beriSesiPenuh($this->siti);
        $baru = $this->nilaiCookieSesi($this->loginWeb()->assertOk());

        $this->webhook($this->klik($data))->assertOk();

        $this->assertSame(BotCallbackHandler::BUKAN_SAYA_SUDAH_DIPAKAI, $this->teksPanggilanTelegramTerakhir('editMessageText'));
        $this->assertTrue($this->sesiAda($baru));
        $this->assertTrue($this->sesiAda($miniApp));
    }

    public function test_notifikasi_login_sukses_memuat_label_waktu_dan_tombol_bukan_saya_berumur_terbatas(): void
    {
        $this->loginWeb()->assertOk();

        $pesan = $this->pesanLoginSukses();
        $this->assertCount(1, $pesan);
        $this->assertStringContainsString('Firefox · Linux', (string) $pesan[0]['text']);
        $this->assertStringContainsString('13-11-2026 08.00 WIB', (string) $pesan[0]['text']);
        $this->assertStringStartsWith(MasukWebService::PREFIKS_BUKAN_SAYA_LOGIN.'.', $this->dataTombolLoginSukses());
        $this->assertLessThanOrEqual(64, strlen($this->dataTombolLoginSukses()));

        $token = TantanganToken::query()->where('tujuan', TantanganToken::TUJUAN_BUKAN_SAYA_WEB)->sole();
        $this->assertSame($this->siti->id, (int) $token->user_id);
        $this->assertTrue($token->kedaluwarsa_pada->equalTo(now()->addHours(MasukWebService::jamBukanSaya())));
        $this->assertNull($token->dipakai_pada);
    }

    public function test_bukan_saya_notifikasi_mencabut_semua_sesi_web_dan_browser_tepercaya_tetapi_mini_app_tetap(): void
    {
        $sesiA = $this->nilaiCookieSesi($this->loginWeb()->assertOk());
        $data = $this->dataTombolLoginSukses();
        $sesiB = $this->nilaiCookieSesi($this->loginWeb()->assertOk());
        $browser = app(BrowserTepercayaService::class)->buat($this->siti, 'Chrome · Windows')['browser'];
        $miniApp = $this->beriSesiPenuh($this->siti);

        $this->webhook($this->klik($data))->assertOk();

        $this->assertFalse($this->sesiAda($sesiA));
        $this->assertFalse($this->sesiAda($sesiB));
        $this->assertSame(0, SesiService::hanyaSesiLogin($this->siti->tokens())->where('name', 'like', SesiService::PREFIX_WEB.'%')->count());
        $this->assertSame(BrowserTepercayaService::ALASAN_BUKAN_SAYA, $browser->fresh()->alasan_cabut);
        $this->assertTrue($this->sesiAda($miniApp), 'Sesi Mini App tidak boleh ikut dicabut.');

        $edit = $this->panggilanTelegramTerakhir('editMessageText');
        $this->assertSame(BotCallbackHandler::BUKAN_SAYA_SESI_DICABUT, $edit['text']);
        $this->assertSame('https://sigap.test/miniapp/?r=%2Fpassword#/password', $this->markupOf($edit)['inline_keyboard'][0][0]['web_app']['url']);

        $audit = $this->auditSatu(AuditAuth::WEB_BUKAN_SAYA);
        ['status' => $statusAudit, 'jalur' => $jalurAudit, 'sesi_web_dicabut' => $sesiDicabut, 'browser_dicabut' => $browserDicabut] = $audit->new_values;
        $this->assertSame(['sesi_dicabut', 'notifikasi', 2, 1], [$statusAudit, $jalurAudit, $sesiDicabut, $browserDicabut]);
        $this->assertNull($this->siti->fresh()->web_terkunci_sampai, 'Tombol tidak boleh mengunci akun.');
    }

    public function test_bukan_saya_notifikasi_gagal_dijawab_seragam_tanpa_efek(): void
    {
        $sesi = $this->nilaiCookieSesi($this->loginWeb()->assertOk());
        $data = $this->dataTombolLoginSukses();
        $id = explode('.', $data)[1];
        $lain = $this->buatPenggunaKredensial('budi.gizi', ['sppg_id' => $this->siti->sppg_id, 'telegram_id' => 7000000009]);

        // Diteruskan akun Telegram lain, dibuat untuk akun lain, MAC palsu, prefiks w1 dengan id token w2.
        $this->webhook($this->klik($data, (int) $lain->telegram_id))->assertOk();
        $this->webhook($this->klik(MasukWebService::dataBukanSayaLogin($id, (int) $lain->telegram_id), (int) $lain->telegram_id))->assertOk();
        $this->webhook($this->klik('w2.'.$id.'.AAAAAAAA'))->assertOk();
        $this->webhook($this->klik(MasukWebService::dataBukanSaya($id, self::CHAT)))->assertOk();

        $this->assertTrue($this->sesiAda($sesi));
        $this->assertNull(TantanganToken::query()->find($id)->dipakai_pada);

        // Kedaluwarsa: tanpa efek, jawaban sama.
        $this->travel(MasukWebService::jamBukanSaya() * 60 + 1)->minutes();
        $this->webhook($this->klik($data))->assertOk();
        $this->assertNull(TantanganToken::query()->find($id)->dipakai_pada);

        $this->assertSame(0, $this->jumlahAudit(AuditAuth::WEB_BUKAN_SAYA));
        $this->assertSame(0, $this->telegramCalls('editMessageText')->count());
        $jawaban = $this->telegramCalls('answerCallbackQuery');
        $this->assertCount(5, $jawaban);
        $this->assertTrue($this->semuaJawabanCallback(BotCallbackHandler::TIDAK_BERLAKU));
    }

    public function test_bukan_saya_notifikasi_sekali_pakai(): void
    {
        $this->loginWeb()->assertOk();
        $data = $this->dataTombolLoginSukses();

        $this->webhook($this->klik($data))->assertOk();
        $sesiBaru = $this->nilaiCookieSesi($this->loginWeb()->assertOk());
        $this->webhook($this->klik($data))->assertOk();

        $this->assertTrue($this->sesiAda($sesiBaru), 'Tombol yang sudah dipakai tidak boleh mencabut sesi baru.');
        $this->assertSame(1, $this->jumlahAudit(AuditAuth::WEB_BUKAN_SAYA));
        $this->assertSame(BotCallbackHandler::TIDAK_BERLAKU, $this->teksPanggilanTelegramTerakhir('answerCallbackQuery'));
    }

    public function test_penyerang_mengganti_sandi_lewat_sesi_web_tidak_mematikan_tombol_bukan_saya(): void
    {
        $curian = $this->nilaiCookieSesi($this->loginWeb()->assertOk());
        $data = $this->dataTombolLoginSukses();

        $this->web('PUT', '/api/v1/auth/password', ['ua' => self::UA, 'cookies' => [SesiWeb::namaCookieSesi() => $curian], 'headers' => $this->header(SesiWeb::csrfSesi($curian)), 'body' => [
            'password_lama' => self::SANDI, 'password' => 'SandiBaru456y', 'password_confirmation' => 'SandiBaru456y',
        ]])->assertOk();

        $this->webhook($this->klik($data))->assertOk();

        $this->assertSame(BotCallbackHandler::BUKAN_SAYA_SESI_DICABUT, $this->teksPanggilanTelegramTerakhir('editMessageText'));
        $this->assertSame(0, $this->siti->tokens()->where('name', 'like', SesiService::PREFIX_WEB.'%')->count());
    }

    // ---------------------------------------------------------------- lain-lain

    public function test_gagal_kirim_bot_menghanguskan_tantangan_tanpa_mengubah_respons(): void
    {
        $this->fakeTelegram(['api.telegram.org/*/sendMessage' => Http::response(['ok' => false, 'error_code' => 403, 'description' => 'Forbidden: bot was blocked by the user'], 403)]);
        $praLogin = $this->praLoginWeb();

        $respons = $this->assertOkJsonPaths($this->masuk($praLogin, 'siti.dapur', self::SANDI), ['langkah' => 'kode']);
        $id = (string) $respons->json('tantangan.id');

        $this->assertNotNull(TantanganToken::query()->find($id)->hangus_pada);
        $this->assertSame(1, $this->jumlahAudit(AuditAuth::WEB_KODE_GAGAL_KIRIM));
    }

    public function test_ubah_password_menghanguskan_tantangan_web_terbuka(): void
    {
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kode = $this->kodeWebTerakhir();

        $this->siti->forceFill(['password' => Hash::make('BaruSekali123')])->save();

        $this->kode($praLogin, $id, $kode)->assertStatus(422);
    }

    public function test_label_browser_dari_user_agent(): void
    {
        $this->assertSame('Firefox · Linux', LabelBrowser::dari(self::UA));
        $this->assertSame('Edge · Windows', LabelBrowser::dari('Mozilla/5.0 (Windows NT 10.0; Win64; x64) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Safari/537.36 Edg/130.0'));
        $this->assertSame('Chrome · Android', LabelBrowser::dari('Mozilla/5.0 (Linux; Android 14) AppleWebKit/537.36 (KHTML, like Gecko) Chrome/130.0 Mobile Safari/537.36'));
        $this->assertSame('Safari · iOS', LabelBrowser::dari('Mozilla/5.0 (iPhone; CPU iPhone OS 17_0 like Mac OS X) AppleWebKit/605.1.15 (KHTML, like Gecko) Version/17.0 Mobile/15E148 Safari/604.1'));
        $this->assertSame('Browser', LabelBrowser::dari('<script>alert(1)</script>'));
        $this->assertSame('Browser', LabelBrowser::dari(null));
    }
}
