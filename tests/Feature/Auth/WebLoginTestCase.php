<?php

namespace Tests\Feature\Auth;

use App\Enums\Role;
use App\Models\User;
use App\Services\Auth\SesiWeb;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Client\Request as HttpRequest;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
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
 * R04-2 alur login web (ADR 2026-11-09 Keputusan 4, 5, 7 + revisi respons seragam 2026-11-23; rencana
 * S-04..S-07, S-15, S-19, S-21; issue #76): CSRF pra-login, satu ember seragam untuk kelima sebab kredensial salah
 * (pengguna diberi tahu, enumerasi tetap tertutup), jalur sandi benar yang jujur (telegram belum terhubung / jatah
 * habis), kode ter-hash sekali pakai + kedaluwarsa + batas percobaan, penguncian kanal web terpisah dari Mini App,
 * tombol "Bukan saya", dan respons login yang tidak pernah memuat token.
 */
/** Basis bersama hasil pemecahan kelas tes besar; isi tes dipindah verbatim ke kelas turunan. */
abstract class WebLoginTestCase extends TestCase
{
    use AlurLogin, BantuanAsersiJsonWeb, BantuanAuditWeb, BantuanLoginWeb, BantuanPenggunaWeb, CreatesSppg, PermintaanWeb, RefreshDatabase;

    protected User $siti;

    protected function setUp(): void
    {
        parent::setUp();
        $this->travelTo(Carbon::parse('2026-11-13 08:00:00'));
        $this->fakeTelegram();

        $this->longgarkanBatasLajuWeb();

        $this->siti = $this->buatPenggunaKredensial('siti.dapur', [
            'sppg_id' => $this->createSppg('SPPG Sukamaju'),
            'telegram_id' => self::CHAT,
            'phone' => '+6281200001111',
        ], ['role' => Role::KepalaSppg]);
    }

    // ---------------------------------------------------------------- helper

    protected function masuk(PraLoginWeb $praLogin, string $identitas, string $password): TestResponse
    {
        return $this->web('POST', '/api/v1/web/auth/masuk', ['ua' => self::UA, 'cookies' => $praLogin->cookie(), 'headers' => $praLogin->header(self::ORIGIN), 'body' => ['identitas' => $identitas, 'password' => $password]]);
    }

    protected function kode(PraLoginWeb $praLogin, string $tantangan, string $kode): TestResponse
    {
        return $this->web('POST', '/api/v1/web/auth/kode', ['ua' => self::UA, 'cookies' => $praLogin->cookie(), 'headers' => $praLogin->header(self::ORIGIN), 'body' => ['tantangan_id' => $tantangan, 'kode' => $kode]]);
    }

    protected function kirimUlang(PraLoginWeb $praLogin, string $tantangan): TestResponse
    {
        return $this->web('POST', '/api/v1/web/auth/kode/kirim-ulang', ['ua' => self::UA, 'cookies' => $praLogin->cookie(), 'headers' => $praLogin->header(self::ORIGIN), 'body' => ['tantangan_id' => $tantangan]]);
    }

    /** Alur penuh: csrf -> masuk -> kode. Mengembalikan respons langkah kode. */
    protected function loginWeb(?User $user = null, string $identitas = 'siti.dapur'): TestResponse
    {
        $user ??= $this->siti;
        $praLogin = $this->praLoginWeb();
        $tantangan = (string) $this->masuk($praLogin, $identitas, self::SANDI)->assertOk()->json('tantangan.id');

        return $this->kode($praLogin, $tantangan, $this->kodeWebTerakhir((int) $user->telegram_id));
    }

    protected function salahKan(string $tantangan, string $benar): string
    {
        return $benar === '000000' ? '111111' : '000000';
    }

    // ---------------------------------------------------------------- csrf pra-login

    /** Badan + header yang relevan, dinormalkan dari id tantangan. */
    protected function sidikRespons(TestResponse $respons): array
    {
        $json = (array) $respons->json();
        $this->assertMatchesRegularExpression('/^[0-9a-z]{26}$/', (string) ($json['tantangan']['id'] ?? ''));
        $json['tantangan']['id'] = 'ULID';

        return [
            'status' => $respons->getStatusCode(),
            'json' => $json,
            'cache' => $respons->headers->get('Cache-Control'),
            'vary' => $respons->headers->get('Vary'),
            'type' => $respons->headers->get('Content-Type'),
            'cookies' => array_map(fn (Cookie $cookieItem) => $cookieItem->getName(), $respons->headers->getCookies()),
        ];
    }

    /** Rekaman PENUH respons galat langkah 1: status, badan, header, dan nama cookie yang ikut dikirim. */
    protected function sidikMasukGagal(TestResponse $respons): array
    {
        return [
            'status' => $respons->getStatusCode(),
            'json' => (array) $respons->json(),
            'cache' => $respons->headers->get('Cache-Control'),
            'vary' => $respons->headers->get('Vary'),
            'type' => $respons->headers->get('Content-Type'),
            'cookies' => array_map(fn (Cookie $cookieItem) => $cookieItem->getName(), $respons->headers->getCookies()),
        ];
    }

    /** Badan + header galat langkah 2 (termasuk `sisa_percobaan`). */
    protected function sidikGalat(TestResponse $respons): array
    {
        return [
            'status' => $respons->getStatusCode(),
            'json' => (array) $respons->json(),
            'cache' => $respons->headers->get('Cache-Control'),
            'type' => $respons->headers->get('Content-Type'),
        ];
    }

    /**
     * Rangkaian penuh satu tantangan (masuk, 6 kode salah, 6 kirim ulang) pada jam virtual yang diketahui ($waktuMulai)
     * agar seluruh cap waktu absolut dapat diperiksa apa adanya. Jumlah pesan bot dikembalikan terpisah.
     *
     * @return array{0: array<string, array<string, mixed>>, 1: int}
     */
    protected function rekamRangkaian(Carbon $waktuMulai, string $identitas, string $sandi): array
    {
        $this->travelTo($waktuMulai->copy());
        // Tiap skenario mulai dari keadaan kanal web yang sama (penghitung gagal & kunci nol) agar sebanding.
        DB::table('users')->update(['web_gagal_login' => 0, 'web_terkunci_sampai' => null, 'web_terkunci_terakhir_pada' => null]);
        $pesanSebelum = count($this->pesanKodeSemua());

        $praLogin = $this->praLoginWeb();
        $rekam = [];

        $masuk = $this->masuk($praLogin, $identitas, $sandi)->assertOk();
        $rekam['masuk'] = $this->sidikRespons($masuk);
        $id = (string) $masuk->json('tantangan.id');

        $rekam['kode.1'] = $this->sidikGalat($this->kode($praLogin, $id, '000000')->assertStatus(422));
        // Jeda 60 detik belum lewat: tidak ada pesan, jadi keadaan tidak boleh bergerak.
        $rekam['kirim_ulang.dini'] = $this->sidikRespons($this->kirimUlang($praLogin, $id)->assertOk());

        // 3 kirim ulang (jatah habis) + percobaan ke-4 yang ditolak jatah, masing-masing diselingi kode salah.
        for ($i = 1; $i <= 4; $i++) {
            $this->travel(61)->seconds();
            $rekam["kirim_ulang.{$i}"] = $this->sidikRespons($this->kirimUlang($praLogin, $id)->assertOk());
            $rekam['kode.'.($i + 1)] = $this->sidikGalat($this->kode($praLogin, $id, '000000')->assertStatus(422));
        }

        // Percobaan ke-6: tantangan sudah hangus karena 5 percobaan.
        $rekam['kode.hangus'] = $this->sidikGalat($this->kode($praLogin, $id, '000000')->assertStatus(422));
        $rekam['kirim_ulang.hangus'] = $this->sidikRespons($this->kirimUlang($praLogin, $id)->assertOk());

        return [$rekam, count($this->pesanKodeSemua()) - $pesanSebelum];
    }

    /** @return list<HttpRequest> semua pesan kode MASUK WEB ke chat mana pun */
    protected function pesanKodeSemua(): array
    {
        $panggilan = $this->telegramCalls('sendMessage');
        $tersaring = $panggilan->filter(fn (HttpRequest $permintaan) => str_contains((string) $permintaan['text'], 'Kode MASUK WEB SiGAP'));

        return $tersaring->values()->all();
    }

    /** @param array<string, array<string, mixed>> $rekam */
    protected function angka(array $rekam, string $prefiks, string $kunci): array
    {
        $nilai = [];

        foreach ($rekam as $nama => $sidik) {
            if (str_starts_with($nama, $prefiks)) {
                $nilai[] = $sidik['json'][$kunci] ?? $sidik['json']['tantangan'][$kunci] ?? null;
            }
        }

        return $nilai;
    }

    /** @return array<string, mixed> */
    protected function klik(string $data, int $fromId = self::CHAT): array
    {
        return [
            'update_id' => random_int(1000, 999999),
            'callback_query' => [
                'id' => 'cb-'.random_int(1, 99999),
                'from' => ['id' => $fromId, 'is_bot' => false, 'first_name' => 'Siti'],
                'message' => ['message_id' => 77, 'chat' => ['id' => $fromId, 'type' => 'private'], 'date' => time()],
                'data' => $data,
            ],
        ];
    }

    protected function nilaiCookieSesi(TestResponse $respons): string
    {
        return (string) $this->cookie($respons, SesiWeb::namaCookieSesi())?->getValue();
    }

    /** @return list<HttpRequest> notifikasi login web sukses ke chat */
    protected function pesanLoginSukses(int $chat = self::CHAT): array
    {
        $pesan = $this->messagesTo($chat);
        $tersaring = $pesan->filter(fn (HttpRequest $permintaan) => str_contains((string) $permintaan['text'], 'Login web SiGAP SPPG'));

        return $tersaring->values()->all();
    }

    protected function dataTombolLoginSukses(): string
    {
        $pesan = $this->pesanLoginSukses();
        $this->assertNotEmpty($pesan, 'Notifikasi login web sukses tidak terkirim.');

        return (string) $this->markupOf(end($pesan))['inline_keyboard'][0][0]['callback_data'];
    }
}
