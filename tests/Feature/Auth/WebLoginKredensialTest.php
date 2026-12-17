<?php

namespace Tests\Feature\Auth;

use App\Models\TantanganToken;
use App\Models\User;
use App\Services\Auth\AuditAuth;
use App\Services\Auth\MasukWebService;
use Illuminate\Hashing\HashManager;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use PHPUnit\Framework\Attributes\DataProvider;

/** Login web: respons kredensial seragam dan kegagalan kode. Basis dan helper bersama: WebLoginTestCase. */
class WebLoginKredensialTest extends WebLoginTestCase
{
    /**
     * Inti anti-enumerasi setelah revisi 2026-11-23 (pengguna yang salah sandi WAJIB diberi tahu): kelima sebab
     * kegagalan kredensial dijawab satu respons yang IDENTIK (status, badan, header, nama cookie), tanpa tantangan
     * apa pun dan tanpa pesan bot. Pesannya digabung ('Identitas atau sandi salah.') dan tidak membawa
     * `sisa_percobaan` maupun `terkunci_sampai`, sehingga pihak luar tetap tidak dapat menebak akun mana yang
     * terdaftar, maupun apakah sebuah akun nonaktif, belum aktivasi, atau sedang terkunci.
     */
    public function test_lima_sebab_kredensial_salah_memberi_respons_identik_tanpa_tantangan(): void
    {
        [$nonaktif, $belum] = $this->siapkanPenggunaLimaSebab();
        $kasus = $this->kasusKredensialSalah();

        $sidik = [];

        foreach ($kasus as $nama => [$identitas, $sandi]) {
            $praLogin = $this->praLoginWeb();
            $sidik[$nama] = $this->sidikMasukGagal($this->masuk($praLogin, $identitas, $sandi)->assertStatus(422));
        }

        $acuan = $sidik['sandi salah'];

        foreach ($sidik as $nama => $sidikItem) {
            $this->assertSame($acuan, $sidikItem, "Respons '{$nama}' berbeda dari 'sandi salah'.");
        }

        // Badan dan header ember seragam, apa adanya: tidak ada alasan selain kredensial_salah, tidak ada angka.
        ['json' => $jsonAcuan, 'cache' => $cacheAcuan, 'cookies' => $cookieAcuan] = $acuan;
        $this->assertSame([
            'message' => 'Identitas atau sandi salah.',
            'errors' => ['password' => ['Identitas atau sandi salah.']],
            'alasan' => 'kredensial_salah',
        ], $jsonAcuan);
        $this->assertSame('no-store, private', $cacheAcuan);
        $this->assertSame([], $cookieAcuan);

        // Tidak satu pun membuat baris tantangan_tokens atau mengirim pesan bot.
        $this->assertSame(0, TantanganToken::query()->count());
        $this->assertCount(0, $this->telegramCalls('sendMessage'));

        $this->assertAuditLimaSebab($nonaktif, $belum);
    }

    /**
     * Sandi BENAR tetapi belum dapat lanjut: dijawab jujur dengan `alasan` sendiri + pesan yang membantu. Jalur ini
     * hanya tercapai oleh pihak yang sudah memasukkan sandi yang benar, jadi tidak memberi informasi enumerasi.
     */
    public function test_sandi_benar_tanpa_telegram_atau_jatah_habis_dijawab_jujur_dengan_alasan_sendiri(): void
    {
        $tanpaTg = $this->buatPenggunaTanpaTelegram('tanpa.telegram', ['sppg_id' => $this->siti->sppg_id]);

        $praLogin = $this->praLoginWeb();
        $this->assertStatusJsonPaths($this->masuk($praLogin, 'tanpa.telegram', self::SANDI), 422, [
            'alasan' => 'telegram_belum_terhubung',
            'message' => MasukWebService::PESAN_TELEGRAM_BELUM_TERHUBUNG,
        ]);

        $this->assertSame(0, TantanganToken::query()->count());
        $this->assertCount(0, $this->telegramCalls('sendMessage'));
        $this->assertSame('telegram_belum_terhubung', $this->hasilAuditLangkah1Untuk($tanpaTg));

        // Jatah tantangan web per akun (5 per 30 menit) habis: juga jujur, tanpa tantangan baru dan tanpa pesan.
        config(['kredensial.token.maks_tantangan' => 5]);

        for ($i = 0; $i < 5; $i++) {
            $praLogin = $this->praLoginWeb();
            $this->masuk($praLogin, 'siti.dapur', self::SANDI)->assertOk()->assertJsonPath('langkah', 'kode');
        }

        $praLogin = $this->praLoginWeb();
        $this->assertStatusJsonPaths($this->masuk($praLogin, 'siti.dapur', self::SANDI), 422, [
            'alasan' => 'terlalu_sering',
            'message' => MasukWebService::PESAN_TANTANGAN_HABIS,
        ]);

        $this->assertCount(5, $this->pesanKode());
        $this->assertSame('terlalu_sering', $this->hasilAuditLangkah1Terakhir($this->siti));
    }

    /** @return array<string, array{0: string, 1: string}> */
    public static function cabangLangkahMasuk(): array
    {
        return [
            'akun tidak ada' => ['tidak.ada', self::SANDI],
            'sandi salah' => ['siti.dapur', 'SalahSekali9'],
            'akun nonaktif' => ['nonaktif', self::SANDI],
            'belum aktivasi' => ['belum', self::SANDI],
            'kanal web terkunci' => ['kunci', self::SANDI],
            'sandi benar' => ['siti.dapur', self::SANDI],
        ];
    }

    /** Waktu seragam: tepat satu Hash::check (sandi asli atau hash tiruan) di setiap cabang. */
    #[DataProvider('cabangLangkahMasuk')]
    public function test_setiap_cabang_langkah_masuk_memanggil_hash_check_tepat_sekali(string $identitas, string $sandi): void
    {
        $sppg = $this->siti->sppg_id;
        $this->buatPenggunaKredensial('nonaktif', ['sppg_id' => $sppg, 'telegram_id' => 7000000001, 'is_active' => false]);
        $this->buatPenggunaTanpaKredensial(['sppg_id' => $sppg, 'telegram_id' => 7000000002, 'username' => 'belum']);
        $kunci = $this->buatPenggunaKredensial('kunci', ['sppg_id' => $sppg, 'telegram_id' => 7000000003]);
        DB::table('users')->where('id', $kunci->id)->update(['web_gagal_login' => 5, 'web_terkunci_sampai' => now()->addMinutes(10)]);
        $praLogin = $this->praLoginWeb();
        $hitung = new class($this->app) extends HashManager
        {
            public int $cek = 0;

            public function check($value, $hashedValue, array $options = []): bool
            {
                $this->cek++;

                return parent::check($value, $hashedValue, $options);
            }
        };
        Hash::swap($hitung);

        // Status berbeda per cabang (422 ember seragam vs 200 langkah kode), biaya hash-nya WAJIB sama.
        $respons = $this->masuk($praLogin, $identitas, $sandi);

        $this->assertContains($respons->getStatusCode(), [200, 422]);
        $this->assertSame(1, $hitung->cek);
    }

    // ---------------------------------------------------------------- kejujuran keadaan tantangan

    /**
     * Keadaan yang dikirim ke peramban harus JUJUR dan benar-benar bergerak: `sisa_percobaan` 4..0 lalu tantangan
     * hangus, `sisa_kirim_ulang` 3..0 dengan kirim ulang dini yang tidak menggeser apa pun. Pesan bot hanya
     * terkirim untuk kirim ulang yang benar-benar dijalankan.
     */
    public function test_rangkaian_kode_dan_kirim_ulang_bergerak_jujur(): void
    {
        [$rekam, $pesan] = $this->rekamRangkaian(now()->copy(), 'siti.dapur', self::SANDI);

        // Pola benar-benar menurun (bukan konstanta yang sama-sama salah).
        $this->assertSame([4, 3, 2, 1, 0, 0], $this->angka($rekam, 'kode.', 'sisa_percobaan'));
        // dini (belum mengirim, tidak bergeser), 3 kirim ulang yang benar-benar terkirim, jatah habis, lalu hangus.
        $this->assertSame([3, 2, 1, 0, 0, 0], $this->angka($rekam, 'kirim_ulang.', 'sisa_kirim_ulang'));
        // 1 pesan saat masuk + 3 kirim ulang yang benar-benar dijalankan.
        $this->assertSame(4, $pesan);
        $this->assertSame(1, TantanganToken::query()->where('tujuan', TantanganToken::TUJUAN_MASUK_WEB)->count());
    }

    /** Masuk ulang di browser yang sama menghanguskan tantangan sebelumnya (kode lamanya tidak berlaku lagi). */
    public function test_masuk_ulang_menghanguskan_tantangan_sebelumnya(): void
    {
        $praLogin = $this->praLoginWeb();
        $pertama = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kodePertama = $this->kodeWebTerakhir();

        $this->masuk($praLogin, 'siti.dapur', self::SANDI)->assertOk();

        $this->assertStatusJsonPaths($this->kode($praLogin, $pertama, $kodePertama), 422, [
            'alasan' => 'kode_tidak_valid',
            'sisa_percobaan' => 0,
        ]);
        $this->assertNotNull(TantanganToken::query()->find($pertama)->hangus_pada);
    }

    // ---------------------------------------------------------------- kode (S-06)

    public function test_kode_sekali_pakai_replay_ditolak_seragam(): void
    {
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kode = $this->kodeWebTerakhir();

        $this->kode($praLogin, $id, $kode)->assertOk();

        $this->kode($praLogin, $id, $kode)->assertStatus(422)
            ->assertExactJson(['message' => 'Kode salah atau kedaluwarsa.', 'errors' => ['kode' => ['Kode salah atau kedaluwarsa.']], 'alasan' => 'kode_tidak_valid', 'sisa_percobaan' => 0]);
        $this->assertSame(1, $this->siti->tokens()->count());
    }

    /**
     * Pesan + `alasan` langkah 2 tetap seragam untuk semua sebab (Keputusan R04 yang TIDAK direvisi).
     * `sisa_percobaan` hanya bergantung pada percobaan yang sudah terpakai pada tantangan yang dikirim peramban;
     * tantangan yang bukan milik browser ini, tidak dikenal, atau milik Mini App sama-sama 0.
     */
    public function test_semua_kegagalan_kode_memberi_galat_yang_sama(): void
    {
        $galat = fn (int $sisa) => ['message' => 'Kode salah atau kedaluwarsa.', 'errors' => ['kode' => ['Kode salah atau kedaluwarsa.']], 'alasan' => 'kode_tidak_valid', 'sisa_percobaan' => $sisa];

        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kode = $this->kodeWebTerakhir();

        // Kode salah (percobaan pertama pada tantangan ini).
        $this->kode($praLogin, $id, $this->salahKan($id, $kode))->assertStatus(422)->assertExactJson($galat(4));
        // Tantangan yang tidak dikenal.
        $this->kode($praLogin, (string) str()->ulid(), $kode)->assertStatus(422)->assertExactJson($galat(0));
        // Tantangan milik browser lain (cookie pra-login lain), walau kode benar.
        $praLoginKedua = $this->praLoginWeb();
        $this->kode($praLoginKedua, $id, $kode)->assertStatus(422)->assertExactJson($galat(0));
        // Tantangan Mini App tidak dapat dipakai di web.
        $praMini = $this->praLogin($this->siti, self::HP);
        $idMini = (string) $this->kirim($praMini, '/api/v1/auth/masuk', ['identitas' => 'siti.dapur', 'password' => self::SANDI, 'device_id' => self::HP])->assertStatus(202)->json('tantangan.id');
        $this->kode($praLogin, $idMini, $this->kodeTerakhir(self::CHAT))->assertStatus(422)->assertExactJson($galat(0));

        // Kode web tetap berlaku untuk browser pemiliknya (gagal di atas tidak menghanguskannya: 1 salah < 5).
        $this->kode($praLogin, $id, $kode)->assertOk();
    }

    public function test_kode_kedaluwarsa_setelah_5_menit(): void
    {
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kode = $this->kodeWebTerakhir();

        $this->travel(5)->minutes();
        $this->travel(1)->seconds();

        $this->kode($praLogin, $id, $kode)->assertStatus(422)->assertJsonPath('alasan', 'kode_tidak_valid');
        $this->assertSame(0, $this->siti->tokens()->count());
    }

    public function test_lima_kode_salah_menghanguskan_tantangan(): void
    {
        $praLogin = $this->praLoginWeb();
        $id = (string) $this->masuk($praLogin, 'siti.dapur', self::SANDI)->json('tantangan.id');
        $kode = $this->kodeWebTerakhir();

        for ($i = 0; $i < 5; $i++) {
            $this->kode($praLogin, $id, $this->salahKan($id, $kode))->assertStatus(422)->assertJsonPath('alasan', 'kode_tidak_valid');
        }

        $this->assertNotNull(TantanganToken::query()->find($id)->hangus_pada);
        $this->kode($praLogin, $id, $kode)->assertStatus(422);
        $this->assertSame(0, $this->siti->tokens()->count());
        // 5 salah + 1 percobaan pada tantangan hangus.
        $this->assertSame(6, $this->jumlahAuditUntuk(AuditAuth::WEB_KODE_GAGAL, $this->siti->id));
    }

    // ---------------------------------------------------------------- kirim ulang

    /**
     * Pengguna untuk tiap sebab kegagalan kredensial.
     *
     * @return array{0: User, 1: User} pengguna nonaktif dan belum aktivasi
     */
    private function siapkanPenggunaLimaSebab(): array
    {
        $sppg = $this->siti->sppg_id;
        $nonaktif = $this->buatPenggunaKredensial('budi.nonaktif', ['sppg_id' => $sppg, 'telegram_id' => 7000000001, 'is_active' => false]);
        $belum = $this->buatPenggunaTanpaKredensial(['sppg_id' => $sppg, 'telegram_id' => 7000000002, 'username' => 'belum.aktif']);
        $terkunci = $this->buatPenggunaKredensial('rina.kunci', ['sppg_id' => $sppg, 'telegram_id' => 7000000003]);
        DB::table('users')->where('id', $terkunci->id)->update(['web_gagal_login' => 5, 'web_terkunci_sampai' => now()->addMinutes(10)]);
        $hapus = $this->buatPenggunaKredensial('dewi.hapus', ['sppg_id' => $sppg, 'telegram_id' => 7000000004]);
        $hapus->delete();

        return [$nonaktif, $belum];
    }

    /** @return array<string, array{0: string, 1: string}> */
    private function kasusKredensialSalah(): array
    {
        return [
            'akun tidak dikenal (username)' => ['tidak.ada', self::SANDI],
            'akun tidak dikenal (telepon)' => ['081299998888', self::SANDI],
            'identitas aneh' => ['%%%', self::SANDI],
            'akun terhapus' => ['dewi.hapus', self::SANDI],
            'sandi salah' => ['siti.dapur', 'SalahSekali9'],
            'akun nonaktif' => ['budi.nonaktif', self::SANDI],
            'belum aktivasi' => ['belum.aktif', self::SANDI],
            'kanal web terkunci' => ['rina.kunci', self::SANDI],
        ];
    }

    /** Audit tetap mencatat sebab SEBENARNYA (yang digabung hanya yang dikirim ke peramban). */
    private function assertAuditLimaSebab(User $nonaktif, User $belum): void
    {
        $this->assertSame(['akun_nonaktif', 'belum_aktivasi', 'sandi_salah', 'terkunci'], $this->hasilAuditLangkah1());
        $this->assertSame('akun_nonaktif', $this->hasilAuditLangkah1Untuk($nonaktif));
        $this->assertSame('belum_aktivasi', $this->hasilAuditLangkah1Untuk($belum));
    }
}
