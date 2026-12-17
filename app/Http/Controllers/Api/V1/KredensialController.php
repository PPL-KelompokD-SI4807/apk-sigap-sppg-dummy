<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Auth\AktivasiRequest;
use App\Http\Requests\Auth\KirimUlangTokenRequest;
use App\Http\Requests\Auth\MasukRequest;
use App\Http\Requests\Auth\ResetDisetujuiRequest;
use App\Http\Requests\Auth\VerifikasiTokenRequest;
use App\Http\Resources\AuthUserResource;
use App\Http\Resources\PermintaanResetResource;
use App\Models\TantanganToken;
use App\Models\User;
use App\Services\Auth\KredensialService;
use App\Services\Auth\PermintaanResetService;
use App\Services\Auth\SesiService;
use App\Services\Auth\TokenSekaliPakaiService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Lapis 2 login R-03 (hanya token pra-login, middleware kemampuan:auth:pra-login):
 * masuk, aktivasi, lupa password (permintaan reset yang wajib disetujui Admin, lalu password baru +
 * token), verifikasi & kirim ulang token 6 digit.
 */
class KredensialController extends ApiController
{
    public function __construct(private readonly KredensialService $kredensial) {}

    /** POST /api/v1/auth/masuk */
    public function masuk(MasukRequest $request): JsonResponse
    {
        $hasil = $this->kredensial->masuk(
            $request->user(),
            (string) $request->validated('identitas'),
            (string) $request->validated('password'),
            ...$this->konteksPerangkat($request),
        );

        return $hasil['langkah'] === 'selesai'
            ? $this->loginPenuh($hasil, $request)
            : $this->tantangan($hasil['tantangan']);
    }

    /** POST /api/v1/auth/aktivasi */
    public function aktivasi(AktivasiRequest $request): JsonResponse
    {
        $tantangan = $this->kredensial->mulaiAktivasi(
            $request->user(),
            $request->safe()->only(['username', 'phone', 'password']),
            ...$this->konteksPerangkat($request),
        );

        return $this->tantangan($tantangan);
    }

    /** GET /api/v1/auth/lupa-password — status permintaan reset terkini milik akun ini (atau null). */
    public function statusLupaPassword(Request $request, PermintaanResetService $permintaan): JsonResponse
    {
        $terkini = $permintaan->terkini($request->user());

        return response()->json(['data' => $terkini === null ? null : (new PermintaanResetResource($terkini))->resolve($request)]);
    }

    /** POST /api/v1/auth/lupa-password — ajukan permintaan reset ke Admin (tanpa token bot). */
    public function mintaReset(Request $request, PermintaanResetService $permintaan): JsonResponse
    {
        [$hasil, $baru] = $permintaan->minta($request->user());

        return response()->json([
            'message' => $baru
                ? 'Permintaan reset password dikirim ke Admin. Admin akan memastikan identitas Anda sebelum menyetujui.'
                : 'Anda sudah punya permintaan reset yang masih berjalan.',
            'data' => (new PermintaanResetResource($hasil))->resolve($request),
        ], $baru ? 201 : 200);
    }

    /** POST /api/v1/auth/lupa-password/lanjut — password baru setelah disetujui (+ token bot). */
    public function lanjutReset(ResetDisetujuiRequest $request): JsonResponse
    {
        $tantangan = $this->kredensial->mulaiResetDisetujui(
            $request->user(),
            (string) $request->validated('password'),
            ...$this->konteksPerangkat($request),
        );

        return $this->tantangan($tantangan);
    }

    /** POST /api/v1/auth/token/verifikasi */
    public function verifikasiToken(VerifikasiTokenRequest $request): JsonResponse
    {
        $hasil = $this->kredensial->selesaikan(
            $request->user(),
            (string) $request->validated('tantangan_id'),
            (string) $request->validated('kode'),
            SesiService::hashPerangkat((string) $request->validated('device_id')),
            $this->praLogin($request),
        );

        return $this->loginPenuh($hasil, $request);
    }

    /** POST /api/v1/auth/token/kirim-ulang */
    public function kirimUlangToken(KirimUlangTokenRequest $request, TokenSekaliPakaiService $token): JsonResponse
    {
        $tantangan = $token->kirimUlang(
            $request->user(),
            $this->praLogin($request),
            (string) $request->validated('tantangan_id'),
            SesiService::hashPerangkat((string) $request->validated('device_id')),
        );

        return $this->tantangan($tantangan);
    }

    private function praLogin(Request $request): PersonalAccessToken
    {
        /** @var PersonalAccessToken $token dijamin middleware kemampuan:auth:pra-login */
        $token = $request->user()->currentAccessToken();

        return $token;
    }

    /**
     * Konteks perangkat + token pra-login yang selalu berjalan bersama ke service kredensial.
     *
     * @return array{string, mixed, PersonalAccessToken}
     */
    private function konteksPerangkat(Request $request): array
    {
        return [
            SesiService::hashPerangkat((string) $request->validated('device_id')),
            $request->validated('label_perangkat'),
            $this->praLogin($request),
        ];
    }

    /** @param array{token: string, user: User, tujuan?: ?string, expires_at?: ?Carbon} $hasil hasil service kredensial */
    private function loginPenuh(array $hasil, Request $request): JsonResponse
    {
        // expires_at = masa sesi bergeser awal (90 hari; Admin 30). Diperpanjang saat dipakai, batas absolut 180 hari.
        return response()->json([
            'langkah' => 'selesai',
            'tujuan' => $hasil['tujuan'] ?? 'masuk',
            'token' => $hasil['token'],
            'token_type' => 'Bearer',
            'token_jenis' => 'penuh',
            'expires_at' => ($hasil['expires_at'] ?? null)?->toIso8601String(),
            'user' => (new AuthUserResource($hasil['user']))->resolve($request),
        ]);
    }

    private function tantangan(TantanganToken $tantangan): JsonResponse
    {
        $jeda = (int) config('kredensial.token.jeda_kirim_ulang_detik', 60);
        $sisaKirimUlang = max(0, (int) config('kredensial.token.maks_kirim_ulang', 3) - $tantangan->kirim_ulang);

        return response()->json([
            'langkah' => 'verifikasi_token',
            'message' => 'Token '.(int) config('kredensial.token.digit', 6).' digit telah dikirim bot SiGAP ke chat Telegram Anda.',
            'tantangan' => [
                'id' => $tantangan->id,
                'tujuan' => $tantangan->tujuan,
                'kedaluwarsa_pada' => $tantangan->kedaluwarsa_pada->toIso8601String(),
                'kirim_ulang_tersedia_pada' => $sisaKirimUlang > 0 ? $tantangan->terkirim_pada->copy()->addSeconds($jeda)->toIso8601String() : null,
                'sisa_kirim_ulang' => $sisaKirimUlang,
                'maks_percobaan' => (int) config('kredensial.token.maks_percobaan', 5),
            ],
        ], 202);
    }
}
