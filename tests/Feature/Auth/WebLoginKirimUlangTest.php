<?php

namespace Tests\Feature\Auth;

use App\Models\TantanganToken;
use App\Services\Auth\AuditAuth;
use Illuminate\Support\Facades\DB;

/** Login web: kirim ulang kode, penguncian kanal, dan batas laju. Basis dan helper bersama: WebLoginTestCase. */
class WebLoginKirimUlangTest extends WebLoginTestCase
{
    public function test_kirim_ulang_memberi_kode_baru_dengan_jeda_dan_batas_serta_respons_seragam(): void
    {
        $praLogin = $this->praLoginWeb();
        $masuk = $this->masuk($praLogin, 'siti.dapur', self::SANDI);
        $id = (string) $masuk->json('tantangan.id');
        $kodeLama = $this->kodeWebTerakhir();

        // Sebelum jeda 60 detik: 200 bentuk sama, tanpa pesan.
        $awal = $this->kirimUlang($praLogin, $id)->assertOk();
        $this->assertSame($this->sidikRespons($masuk), $this->sidikRespons($awal));
        $this->assertCount(1, $this->pesanKode());

        for ($i = 1; $i <= 3; $i++) {
            $this->travel(61)->seconds();
            $this->kirimUlang($praLogin, $id)->assertOk()->assertJsonPath('tantangan.id', $id);
            $this->assertCount(1 + $i, $this->pesanKode());
        }

        // Batas 3 kirim ulang.
        $this->travel(61)->seconds();
        $this->kirimUlang($praLogin, $id)->assertOk();
        $this->assertCount(4, $this->pesanKode());

        // Kode lama tidak berlaku; kode terbaru berlaku.
        $kodeBaru = $this->kodeWebTerakhir();
        if ($kodeBaru !== $kodeLama) {
            $this->kode($praLogin, $id, $kodeLama)->assertStatus(422);
        }
        $this->kode($praLogin, $id, $kodeBaru)->assertOk();
    }

    /**
     * Kirim ulang untuk tantangan yang bukan milik browser ini dan untuk id yang tidak dikenal: satu deskriptor
     * MATI yang sama (tanpa hitung mundur, tanpa jatah), tanpa pesan bot dan tanpa menyentuh tantangan aslinya.
     */
    public function test_kirim_ulang_milik_browser_lain_atau_tidak_dikenal_sama_matinya(): void
    {
        $praLoginA = $this->praLoginWeb();
        $id = (string) $this->masuk($praLoginA, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $this->assertCount(1, $this->pesanKode());

        $this->travel(61)->seconds();
        $praLoginB = $this->praLoginWeb();
        $mati = $this->sidikRespons($this->kirimUlang($praLoginB, $id)->assertOk());

        $this->assertSame($mati, $this->sidikRespons($this->kirimUlang($praLoginB, (string) str()->ulid())->assertOk()));
        ['tantangan' => $tantanganMati] = $mati['json'];
        $this->assertSame(0, $tantanganMati['sisa_kirim_ulang']);
        $this->assertSame(now()->toIso8601String(), $tantanganMati['kedaluwarsa_pada']);
        $this->assertSame(now()->toIso8601String(), $tantanganMati['kirim_ulang_tersedia_pada']);
        $this->assertCount(1, $this->pesanKode());

        // Tantangan aslinya tidak bergeser: pemiliknya masih punya 3 jatah kirim ulang.
        $this->kirimUlang($praLoginA, $id)->assertOk()->assertJsonPath('tantangan.sisa_kirim_ulang', 2);
        $this->assertCount(2, $this->pesanKode());
    }

    /** Jeda 60 detik belum lewat: tidak ada pesan, jadi hitung mundur dan jatah TIDAK boleh ikut bergeser. */
    public function test_kirim_ulang_dini_tidak_menggeser_hitung_mundur_maupun_jatah(): void
    {
        $praLogin = $this->praLoginWeb();
        $masuk = $this->masuk($praLogin, 'siti.dapur', self::SANDI)->assertOk()
            ->assertJsonPath('tantangan.sisa_kirim_ulang', 3);
        $id = (string) $masuk->json('tantangan.id');
        $tersedia = (string) $masuk->json('tantangan.kirim_ulang_tersedia_pada');
        $kedaluwarsa = (string) $masuk->json('tantangan.kedaluwarsa_pada');

        $this->travel(30)->seconds();

        $this->assertOkJsonPaths($this->kirimUlang($praLogin, $id), [
            'tantangan.kirim_ulang_tersedia_pada' => $tersedia,
            'tantangan.kedaluwarsa_pada' => $kedaluwarsa,
            'tantangan.sisa_kirim_ulang' => 3,
        ]);
        $this->assertCount(1, $this->pesanKode());

        // Setelah jeda lewat: benar-benar mengirim, jatah berkurang, hitung mundur bergeser.
        $this->travel(31)->seconds();
        $this->assertOkJsonPaths($this->kirimUlang($praLogin, $id), [
            'tantangan.kirim_ulang_tersedia_pada' => now()->addSeconds(60)->toIso8601String(),
            'tantangan.kedaluwarsa_pada' => now()->addMinutes(5)->toIso8601String(),
            'tantangan.sisa_kirim_ulang' => 2,
        ]);
        $this->assertCount(2, $this->pesanKode());
    }

    /** Jatah kirim ulang habis dan tantangan hangus: jujur (sisa 0), tetap tanpa pesan dan tanpa membocorkan sebab. */
    public function test_kirim_ulang_jujur_saat_jatah_habis_akun_terkunci_dan_tantangan_hangus(): void
    {
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');

        for ($i = 1; $i <= 3; $i++) {
            $this->travel(61)->seconds();
            $this->kirimUlang($praLogin, $id)->assertOk()->assertJsonPath('tantangan.sisa_kirim_ulang', 3 - $i);
        }

        // Jatah habis: sisa 0, kode terakhir masih berlaku sampai kedaluwarsa_pada, tidak ada pesan baru.
        $this->travel(61)->seconds();
        $this->assertOkJsonPaths($this->kirimUlang($praLogin, $id), [
            'tantangan.sisa_kirim_ulang' => 0,
            'tantangan.kedaluwarsa_pada' => now()->subSeconds(61)->addMinutes(5)->toIso8601String(),
        ]);
        $this->assertCount(4, $this->pesanKode());

        // Kanal web terkunci: tantangan tidak dapat dipakai lagi -> deskriptor mati.
        DB::table('users')->where('id', $this->siti->id)->update(['web_gagal_login' => 5, 'web_terkunci_sampai' => now()->addMinutes(15)]);
        $this->assertOkJsonPaths($this->kirimUlang($praLogin, $id), [
            'tantangan.sisa_kirim_ulang' => 0,
            'tantangan.kedaluwarsa_pada' => now()->toIso8601String(),
            'tantangan.kirim_ulang_tersedia_pada' => now()->toIso8601String(),
        ]);

        // Tantangan hangus (mis. tombol "Bukan saya"): sama bentuknya, tanpa pesan.
        DB::table('users')->where('id', $this->siti->id)->update(['web_gagal_login' => 0, 'web_terkunci_sampai' => null]);
        TantanganToken::query()->whereKey($id)->update(['hangus_pada' => now()]);
        $this->assertOkJsonPaths($this->kirimUlang($praLogin, $id), [
            'tantangan.sisa_kirim_ulang' => 0,
            'tantangan.kedaluwarsa_pada' => now()->toIso8601String(),
        ]);
        $this->assertCount(4, $this->pesanKode());
    }

    // ---------------------------------------------------------------- penguncian kanal web (S-07)

    public function test_lima_sandi_salah_mengunci_kanal_web_saja_dan_mini_app_tetap_bisa_masuk(): void
    {
        for ($i = 0; $i < 5; $i++) {
            $praLogin = $this->praLoginWeb();
            $this->masuk($praLogin, 'siti.dapur', 'SalahSekali9')->assertStatus(422);
        }

        $segar = $this->siti->fresh();
        $this->assertNotNull($segar->web_terkunci_sampai);
        $this->assertTrue($segar->web_terkunci_sampai->equalTo(now()->addMinutes(15)));
        $this->assertSame(1, $this->jumlahAudit(AuditAuth::WEB_TERKUNCI));
        // Penguncian Mini App tidak tersentuh.
        $this->assertSame(0, (int) $segar->failed_login_attempts);
        $this->assertNull($segar->locked_until);

        // Sandi benar saat terkunci: ember seragam yang sama (tanpa membocorkan bahwa akun terkunci), tanpa kode.
        $praLogin = $this->praLoginWeb();
        $this->assertStatusJsonPaths($this->masuk($praLogin, 'siti.dapur', self::SANDI), 422, [
            'alasan' => 'kredensial_salah',
        ])->assertJsonMissingPath('terkunci_sampai');
        $this->assertSame([], $this->pesanKode());

        // Mini App tetap bisa login penuh (initData + sandi + token bot).
        $token = $this->loginPenuh($this->siti, 'siti.dapur', self::SANDI);
        $this->assertNotSame('', $token);

        // Setelah 15 menit kanal web terbuka lagi.
        $this->travel(15)->minutes();
        $this->travel(1)->seconds();
        $this->loginWeb()->assertOk();
        $this->assertSame(0, (int) $this->siti->fresh()->web_gagal_login);
    }

    /**
     * Penguncian kanal web tetap persis seperti sebelumnya (maks 5 gagal -> 15 menit) DAN tetap masuk ember
     * seragam: keenam respons (5 sandi salah + 1 sandi benar saat terkunci) harus identik, tanpa `alasan: terkunci`,
     * tanpa `terkunci_sampai`, dan tanpa `Retry-After`, sehingga penyerang tidak tahu bahwa akun ini kini terkunci.
     */
    public function test_penguncian_lima_gagal_tetap_berlaku_dan_tetap_masuk_ember_seragam(): void
    {
        $sidik = [];

        for ($i = 0; $i < 5; $i++) {
            $praLogin = $this->praLoginWeb();
            $sidik[] = $this->sidikMasukGagal($this->masuk($praLogin, 'siti.dapur', 'SalahSekali9')->assertStatus(422));
        }

        $terkunciSampai = $this->siti->fresh()->web_terkunci_sampai;
        $this->assertTrue($terkunciSampai->equalTo(now()->addMinutes(15)));

        // Percobaan ke-6 dengan sandi BENAR, kanal terkunci: rekaman penuh tetap sama dengan kelima sebelumnya.
        $praLogin = $this->praLoginWeb();
        $respons = $this->masuk($praLogin, 'siti.dapur', self::SANDI)->assertStatus(422);
        $this->assertNull($respons->headers->get('Retry-After'));
        $sidik[] = $this->sidikMasukGagal($respons);

        foreach ($sidik as $i => $sidikItem) {
            $this->assertSame($sidik[0], $sidikItem, 'Respons percobaan ke-'.($i + 1).' berbeda.');
        }

        $this->assertSame([], $this->pesanKode());
        $this->assertSame(0, TantanganToken::query()->count());
        $this->assertSame(1, $this->jumlahAudit(AuditAuth::WEB_TERKUNCI));
        // Sebab sebenarnya tetap terbaca di audit: 5 sandi_salah lalu 1 terkunci.
        $hasil = $this->hasilAuditLangkah1(urutanKejadian: true);
        $this->assertSame(['sandi_salah', 'sandi_salah', 'sandi_salah', 'sandi_salah', 'sandi_salah', 'terkunci'], $hasil);
    }

    public function test_terkunci_lagi_dalam_24_jam_menjadi_60_menit(): void
    {
        $gagalLimaKali = function (): void {
            for ($i = 0; $i < 5; $i++) {
                $praLogin = $this->praLoginWeb();
                $this->masuk($praLogin, 'siti.dapur', 'SalahSekali9')->assertStatus(422);
            }
        };

        $gagalLimaKali();
        $terkunciSampai = $this->siti->fresh()->web_terkunci_sampai;
        $this->assertTrue($terkunciSampai->equalTo(now()->addMinutes(15)));

        $this->travel(16)->minutes();
        $gagalLimaKali();
        $terkunciSampai = $this->siti->fresh()->web_terkunci_sampai;
        $this->assertTrue($terkunciSampai->equalTo(now()->addMinutes(60)));
        $this->assertSame(2, $this->jumlahAudit(AuditAuth::WEB_TERKUNCI));
    }

    public function test_kode_salah_ikut_menghitung_penguncian_web_dan_kode_benar_ditolak_saat_terkunci(): void
    {
        // 4 kode salah pada tantangan pertama, lalu sandi salah sekali -> 5 gagal -> terkunci.
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kode = $this->kodeWebTerakhir();

        for ($i = 0; $i < 4; $i++) {
            $this->kode($praLogin, $id, $this->salahKan($id, $kode))->assertStatus(422);
        }

        $praLoginKedua = $this->praLoginWeb();
        $this->masuk($praLoginKedua, 'siti.dapur', 'SalahSekali9')->assertStatus(422);
        $this->assertNotNull($this->siti->fresh()->web_terkunci_sampai);

        // Kode benar pada tantangan yang masih terbuka -> ditolak seragam selama terkunci.
        $this->kode($praLogin, $id, $kode)->assertStatus(422)->assertJsonPath('alasan', 'kode_tidak_valid');
        $this->assertSame(0, $this->siti->tokens()->count());
    }

    // ---------------------------------------------------------------- batas laju

    public function test_batas_laju_masuk_per_identitas_dan_per_ip(): void
    {
        config([
            'kredensial.web.throttle.masuk_per_identitas' => 5,
            'kredensial.web.throttle.masuk_per_ip_per_menit' => 10,
        ]);
        $praLogin = $this->praLoginWeb();

        for ($i = 0; $i < 5; $i++) {
            $this->masuk($praLogin, 'Siti.Dapur', 'SalahSekali9')->assertStatus(422);
        }

        // Identitas sama (ter-normalisasi: huruf besar/kecil, @) -> 429; identitas lain dari IP sama masih boleh
        // (sampai batas IP; akun yang tidak ada dijawab 422 ember seragam, bukan 429).
        $this->masuk($praLogin, '@siti.dapur', self::SANDI)->assertStatus(429)->assertHeader('Retry-After');
        $this->masuk($praLogin, 'tidak.ada', self::SANDI)->assertStatus(422);

        for ($i = 0; $i < 4; $i++) {
            $this->masuk($praLogin, 'lain'.$i, self::SANDI)->assertStatus(422);
        }

        // 10 per menit per IP.
        $this->masuk($praLogin, 'lagi.lain', self::SANDI)->assertStatus(429);
    }

    public function test_batas_laju_seluruh_web_auth_30_per_menit_per_ip_tanpa_pemutus_global(): void
    {
        config(['kredensial.web.throttle.per_ip_per_menit' => 30]);
        $headerKlien = ['X-Sigap-Klien' => 'web'];

        for ($i = 0; $i < 30; $i++) {
            $this->web('GET', '/api/v1/web/auth/csrf', ['ua' => self::UA, 'headers' => $headerKlien])->assertOk();
        }
        $this->web('GET', '/api/v1/web/auth/csrf', ['ua' => self::UA, 'headers' => $headerKlien])->assertStatus(429)->assertHeader('Retry-After');

        // IP lain tidak terpengaruh (tanpa pemutus arus global).
        $this->withServerVariables(['REMOTE_ADDR' => '198.51.100.77'])
            ->getJson('/api/v1/web/auth/csrf', $headerKlien)->assertOk();
    }

    // ---------------------------------------------------------------- validasi

    public function test_validasi_format_masuk_dan_kode(): void
    {
        $praLogin = $this->praLoginWeb();

        $this->masuk($praLogin, '', '')->assertStatus(422)->assertJsonValidationErrors(['identitas', 'password']);
        $this->kode($praLogin, 'bukan-ulid', '12ab')->assertStatus(422)->assertJsonValidationErrors(['tantangan_id', 'kode']);
        $this->kirimUlang($praLogin, '')->assertStatus(422)->assertJsonValidationErrors(['tantangan_id']);
        $this->assertSame([], $this->pesanKode());
    }

    // ---------------------------------------------------------------- tombol "Bukan saya" (S-19)
}
