<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\AuditLog;
use App\Models\BrowserTepercaya;
use App\Models\User;
use App\Services\Auth\SesiWeb;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Illuminate\Testing\TestResponse;
use Symfony\Component\HttpFoundation\Cookie;
use Tests\Support\AlurLogin;
use Tests\Support\BantuanAsersiJsonWeb;
use Tests\Support\BantuanAuditWeb;
use Tests\Support\BantuanLoginWeb;
use Tests\Support\BantuanPenggunaWeb;
use Tests\Support\CreatesSppg;
use Tests\Support\PermintaanWeb;
use Tests\Support\PraLoginWeb;
use Tests\TestCase;

/**
 * R04-3 browser tepercaya "Ingat browser ini 30 hari" (ADR 2026-11-09 Keputusan 6, A2, Q1-Q3; rencana S-08, S-09,
 * S-10, S-12, S-15): hanya melewati kode (sandi tetap wajib), cookie `__Host-sigap_tb` (selektor.validator, validator
 * disimpan SHA-256), tetap 30 hari, maks 5 terpisah dari kuota sesi, Admin dikecualikan, pencabutan otomatis dan
 * berantai, sesi turunan bebas idle 12 jam tetapi tidak melewati berlaku_sampai browser. Juga issue #79 (invarian
 * jenis sesi) dan #78 (audit sesi mencatat jenis).
 */
/** Basis bersama hasil pemecahan kelas tes besar; isi tes dipindah verbatim ke kelas turunan. */
abstract class WebBrowserTepercayaTestCase extends TestCase
{
    use AlurLogin, BantuanAsersiJsonWeb, BantuanAuditWeb, BantuanLoginWeb, BantuanPenggunaWeb, CreatesSppg, PermintaanWeb, RefreshDatabase;

    protected const CHAT_BUDI = 7012345670;

    protected const CHAT_ADMIN = 7012345679;

    protected User $siti;

    protected User $budi;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-13 08:00:00'));
        $this->fakeTelegram();

        $this->longgarkanBatasLajuWeb(longgarkanTantangan: true);

        $sppg = $this->createSppg('SPPG Sukamaju');
        $this->siti = $this->buatPenggunaKredensial('siti.dapur', ['sppg_id' => $sppg, 'telegram_id' => self::CHAT], ['role' => Role::KepalaSppg]);
        $this->budi = $this->buatPenggunaKredensial('budi.dapur', ['sppg_id' => $sppg, 'telegram_id' => self::CHAT_BUDI], ['role' => Role::KepalaSppg]);
        $this->admin = $this->buatAdminKredensial('admin.pusat', ['telegram_id' => self::CHAT_ADMIN]);
    }

    // ---------------------------------------------------------------- helper

    /** Permintaan API jalur cookie sesi web (metode pengubah: Origin + CSRF sesi). */
    /** @param array{body?: array<string, mixed>, cookieTambahan?: array<string, string>} $opsi */
    protected function api(string $method, string $uri, string $sesi, array $opsi = []): TestResponse
    {
        ['body' => $body, 'cookieTambahan' => $cookieTambahan] = $opsi + ['body' => [], 'cookieTambahan' => []];
        $headers = ['X-Sigap-Klien' => 'web'];

        if ($method !== 'GET') {
            $headers += ['Origin' => self::ORIGIN, 'X-CSRF-Token' => SesiWeb::csrfSesi($sesi)];
        }

        return $this->web($method, $uri, ['ua' => self::UA, 'cookies' => [SesiWeb::namaCookieSesi() => $sesi] + $cookieTambahan, 'headers' => $headers, 'body' => $body]);
    }

    protected function cookieTb(TestResponse $respons): ?Cookie
    {
        return $this->cookie($respons, '__Host-sigap_tb');
    }

    protected function cookieSesi(TestResponse $respons): ?Cookie
    {
        return $this->cookie($respons, '__Host-sigap_sesi');
    }

    /** @return array<string, string> */
    /** @return array<string, string> cookie browser tepercaya bila nilainya ada */
    protected function tb(?string $nilaiTb): array
    {
        return $nilaiTb === null ? [] : ['__Host-sigap_tb' => $nilaiTb];
    }

    /** @param array{tb?: ?string, praLogin?: ?PraLoginWeb} $opsi */
    protected function masuk(string $identitas, string $sandi, array $opsi = []): TestResponse
    {
        ['tb' => $nilaiTb, 'praLogin' => $praLogin] = $opsi + ['tb' => null, 'praLogin' => null];
        $praLogin ??= $this->praLoginWeb();

        return $this->web('POST', '/api/v1/web/auth/masuk', ['ua' => self::UA, 'cookies' => $praLogin->cookie() + $this->tb($nilaiTb), 'headers' => $praLogin->header(self::ORIGIN), 'body' => ['identitas' => $identitas, 'password' => $sandi]]);
    }

    /** Alur penuh sandi + kode. */
    protected function loginKode(User $user, bool $ingat, ?string $nilaiTb = null): TestResponse
    {
        $praLogin = $this->praLoginWeb();
        $masuk = $this->masuk((string) $user->username, self::SANDI, ['tb' => $nilaiTb, 'praLogin' => $praLogin])->assertOk()->assertJsonPath('langkah', 'kode');

        return $this->web('POST', '/api/v1/web/auth/kode', ['ua' => self::UA, 'cookies' => $praLogin->cookie() + $this->tb($nilaiTb), 'headers' => $praLogin->header(self::ORIGIN), 'body' => array_filter([
            'tantangan_id' => (string) $masuk->json('tantangan.id'),
            'kode' => $this->kodeWebTerakhir((int) $user->telegram_id),
            'ingat_browser' => $ingat ?: null,
        ], fn ($nilai) => $nilai !== null)]);
    }

    /** @return array{tb: string, sesi: string} login kode dengan "Ingat browser ini" */
    protected function ingat(?User $user = null): array
    {
        $respons = $this->loginKode($user ?? $this->siti, true)->assertOk();

        return ['tb' => (string) $this->cookieTb($respons)?->getValue(), 'sesi' => (string) $this->cookieSesi($respons)?->getValue()];
    }

    protected function auditAda(string $event, ?User $user = null): bool
    {
        return AuditLog::query()->withoutGlobalScopes()->where('event', $event)->where('auditable_id', ($user ?? $this->siti)->id)->exists();
    }

    // ---------------------------------------------------------------- pembuatan (S-08, S-15)

    protected function barisLangsung(User $user): string
    {
        $selektor = str_repeat('s', 22);
        $validator = str_repeat('v', 43);
        $browser = new BrowserTepercaya;
        $browser->forceFill([
            'user_id' => $user->id, 'selektor' => $selektor, 'validator_hash' => hash('sha256', $validator),
            'diverifikasi_pada' => now(), 'berlaku_sampai' => now()->addDays(30),
        ])->save();

        return $selektor.'.'.$validator;
    }

    // ---------------------------------------------------------------- kuota (S-08, Q2)

    protected function pulihkan(): void
    {
        // Pulihkan memicu pencabutan juga untuk browser yang belum dicabut (baris dibuat ulang setelah hapus).
        $this->siti->deleteQuietly();
        $this->siti->restore();
    }
}
