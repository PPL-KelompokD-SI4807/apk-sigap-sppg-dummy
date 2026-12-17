<?php

namespace App\Services\Auth;

use App\Models\BrowserTepercaya;
use App\Models\PerangkatTepercaya;
use App\Models\User;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Relations\Relation;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Validasi token terhadap masa berlaku, pencatatan pemakaian, dan query sesi yang masih berlaku.
 *
 * Diekstrak verbatim dari SesiService (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai SesiService dan urutan/logika di dalamnya tidak diubah.
 */
trait MemvalidasiMasaSesi
{
    /**
     * Callback Sanctum::authenticateAccessTokensUsing (setiap request ber-Bearer). Token yang dikenali tetapi
     * kedaluwarsa ditolak dan request ditandai agar 401 membawa `alasan: sesi_kedaluwarsa`.
     */
    public function validasiToken(PersonalAccessToken $token, bool $sah): bool
    {
        // Penolakan silang R-04 (sebelum pemeriksaan masa, tanpa `alasan`): token web hanya sah lewat cookie,
        // token lain hanya sah lewat Bearer. Jalur dibaca dari request() global; jalur tidak dikenal = Bearer, jadi
        // pemeriksaan ini fail closed HANYA untuk token web. Bila request() berbeda dari request guard, token
        // Mini App lewat cookie bisa lolos di sini; itu ditutup oleh PastikanJalurSesi (pemeriksaan kedua pada
        // request pipeline, sesudah auth:sanctum dan sebelum controller).
        if (self::tokenWeb($token) !== SesiWeb::jalurCookie(request()) || ! self::jenisKonsisten($token)) {
            return false;
        }

        $user = $token->tokenable;

        if (! $user instanceof User) {
            return $sah;
        }

        if ($this->tokenKedaluwarsa($token, $user)) {
            $this->tanganiTokenKedaluwarsa($token);

            return false;
        }

        return $sah;
    }

    /** True bila salah satu batas masa token sudah lewat (urutan pemeriksaan sama seperti sebelumnya). */
    private function tokenKedaluwarsa(PersonalAccessToken $token, User $user): bool
    {
        $berlakuSampai = $token->expires_at;

        return ($berlakuSampai !== null && $berlakuSampai->isPast())
            || $this->kedaluwarsaEfektif($token, $user)->isPast()
            // Token lama tanpa expires_at belum pernah dijepit ke kepercayaan perangkat: periksa langsung
            // (satu kueri, hanya sampai pemakaian pertamanya mengisi expires_at).
            || ($berlakuSampai === null && self::tokenPenuh($token) && ($this->perangkatSampai($token, $user)?->isPast() ?? false))
            // Sesi turunan browser tepercaya (R04-3): browser dicabut/lewat 30 hari -> sesi berakhir (fail closed,
            // melengkapi penghapusan berantai saat pencabutan).
            || ($this->browserSampai($token, $user)?->isPast() ?? false);
    }

    /** Tandai request sebagai sesi kedaluwarsa; sesi web yang berakhir dicabut di server (S-22). */
    private function tanganiTokenKedaluwarsa(PersonalAccessToken $token): void
    {
        request()->attributes->set(GalatAuth::ATRIBUT_SESI_KEDALUWARSA, true);

        // Sesi Mini App tetap seperti PR #55 (dibersihkan saat login berikutnya).
        if (self::tokenWeb($token)) {
            $token->delete();
        }
    }

    /**
     * Listener TokenAuthenticated (dan pertukaran initData `sesi_aktif`): tulis last_used_at dan, untuk token
     * login penuh, geser expires_at ke min(sekarang + masaHari, batas absolut). Maksimal SATU UPDATE per token
     * per jeda (bukan setiap request). UPDATE bersyarat: request paralel tidak menulis/mengaudit ganda.
     * Perpanjangan pertama pada hari kalender baru dicatat di audit (tanpa nilai token).
     */
    public function catatPemakaian(PersonalAccessToken $token): void
    {
        $user = $token->tokenable;

        if (! $user instanceof User || ! $user->canAuthenticate() || ! $token->exists) {
            return;
        }

        $sekarang = now();

        if (! $this->waktunyaCatatPemakaian($token, $sekarang)) {
            return;
        }

        $sebelumnya = $token->last_used_at ?? $token->created_at;
        $nilai = $this->nilaiPemakaianBaru($token, $user, $sekarang);

        if (! $this->tulisPemakaian($token, $nilai, $sekarang)) {
            return;
        }

        $token->forceFill($nilai)->syncOriginal();
        $this->tandaiCookieSesiBaru($token, $nilai);
        $this->catatAuditPerpanjangan($token, $nilai, $sebelumnya);
    }

    /** True bila jeda tulis sudah lewat, atau token penuh lama belum punya expires_at (wajib dijepit). */
    private function waktunyaCatatPemakaian(PersonalAccessToken $token, Carbon $sekarang): bool
    {
        $tanpaKedaluwarsa = self::tokenPenuh($token) && $token->expires_at === null;
        $ambang = $sekarang->copy()->subMinutes($this->jedaTulisMenit($token));

        return $tanpaKedaluwarsa || $token->last_used_at === null || ! $token->last_used_at->gt($ambang);
    }

    /**
     * Nilai last_used_at (dan expires_at untuk token penuh) hasil pergeseran masa sesi.
     *
     * @return array{last_used_at: Carbon, expires_at?: Carbon}
     */
    private function nilaiPemakaianBaru(PersonalAccessToken $token, User $user, Carbon $sekarang): array
    {
        $nilai = ['last_used_at' => $sekarang];

        if (self::tokenPenuh($token)) {
            $sampai = $sekarang->copy()->addDays($this->masaHari($user))->min($this->batasAbsolut($token));

            if ($this->kenaIdle($token)) {
                $sampai = $sampai->min($sekarang->copy()->addHours($this->idleWebJam()));
            }

            $perangkat = $this->perangkatSampai($token, $user);
            $sampai = $perangkat === null ? $sampai : $sampai->min($perangkat);
            $browser = $this->browserSampai($token, $user);
            $nilai['expires_at'] = $browser === null ? $sampai : $sampai->min($browser);
        }

        return $nilai;
    }

    /**
     * UPDATE bersyarat satu kali: hanya request yang masih melihat last_used_at lama (atau expires_at
     * kosong untuk token penuh lama) yang menulis. True bila baris ini yang menulis.
     *
     * @param  array{last_used_at: Carbon, expires_at?: Carbon}  $nilai
     */
    private function tulisPemakaian(PersonalAccessToken $token, array $nilai, Carbon $sekarang): bool
    {
        $ambang = $sekarang->copy()->subMinutes($this->jedaTulisMenit($token));
        $tanpaKedaluwarsa = self::tokenPenuh($token) && $token->expires_at === null;

        $diubah = PersonalAccessToken::query()->whereKey($token->getKey())
            ->where(function ($kueri) use ($ambang, $tanpaKedaluwarsa): void {
                $kueri->whereNull('last_used_at')->orWhere('last_used_at', '<=', $ambang);

                if ($tanpaKedaluwarsa) {
                    $kueri->orWhereNull('expires_at');
                }
            })
            ->update($nilai);

        return $diubah === 1;
    }

    /**
     * Jalur cookie: SesiWebCookie menerbitkan ulang cookie dengan Max-Age = expires_at baru.
     *
     * @param  array{last_used_at: Carbon, expires_at?: Carbon}  $nilai
     */
    private function tandaiCookieSesiBaru(PersonalAccessToken $token, array $nilai): void
    {
        ['expires_at' => $berlakuSampai] = $nilai + ['expires_at' => null];

        if (self::tokenPenuh($token) && self::tokenWeb($token) && $berlakuSampai instanceof Carbon) {
            request()->attributes->set(SesiWeb::ATRIBUT_SAMPAI, $berlakuSampai->copy());
        }
    }

    /**
     * Audit perpanjangan pertama token penuh pada hari kalender baru (tanpa nilai token).
     *
     * @param  array{last_used_at: Carbon, expires_at?: Carbon}  $nilai
     */
    private function catatAuditPerpanjangan(PersonalAccessToken $token, array $nilai, ?Carbon $sebelumnya): void
    {
        ['last_used_at' => $sekarang, 'expires_at' => $berlakuSampai] = $nilai + ['expires_at' => null];
        $user = $token->tokenable;

        if (! self::tokenPenuh($token) || ! $user instanceof User || ! $berlakuSampai instanceof Carbon) {
            return;
        }

        if ($sebelumnya !== null && $sebelumnya->isSameDay($sekarang)) {
            return;
        }

        AuditAuth::catat($user, AuditAuth::SESI_DIPERPANJANG, [
            'sesi_id' => (int) $token->getKey(),
            'perangkat_id' => $token->getAttribute('perangkat_tepercaya_id'),
            'berlaku_sampai' => $berlakuSampai->toIso8601String(),
            'jenis' => self::jenis($token),
        ]);
    }

    /** Batas yang tidak dapat diperpanjang: min(login + batas absolut, akhir kepercayaan perangkat/browser). */
    public function batasAkhir(PersonalAccessToken $token, User $user): Carbon
    {
        $batas = $this->batasAbsolut($token);
        $perangkat = $this->perangkatSampai($token, $user);
        $browser = $this->browserSampai($token, $user);

        $batas = $perangkat === null ? $batas : $batas->min($perangkat);

        return $browser === null ? $batas : $batas->min($browser);
    }

    /**
     * Batasi kueri token pada yang masih berlaku menurut kedaluwarsaEfektif() (versi SQL).
     *
     * @template T of Builder|Relation
     *
     * @param  T  $query
     * @return T
     */
    public function hanyaBerlaku(Builder|Relation $query, User $user): Builder|Relation
    {
        $sekarang = now();

        return $query
            ->where('created_at', '>', $sekarang->copy()->subDays($this->batasAbsolutHari()))
            ->whereRaw('COALESCE(last_used_at, created_at) > ?', [$sekarang->copy()->subDays($this->masaHari($user))])
            ->where(fn ($kueri) => $kueri->whereNull('expires_at')->orWhere('expires_at', '>', $sekarang))
            // Idle sesi web (Q3); sesi turunan browser tepercaya dikecualikan (dikecualikanDariIdle).
            ->where(fn ($kueri) => $kueri->where('name', 'not like', self::PREFIX_WEB.'%')
                ->orWhereNotNull('browser_tepercaya_id')
                ->orWhereRaw('COALESCE(last_used_at, created_at) > ?', [$sekarang->copy()->subHours($this->idleWebJam())]))
            // Sesi turunan browser tepercaya hanya berlaku selama browser itu berlaku (fail closed, R04-3).
            ->where(fn ($kueri) => $kueri->whereNull('browser_tepercaya_id')->orWhereIn(
                'browser_tepercaya_id',
                BrowserTepercaya::query()->select('id')->where('user_id', $user->getKey())->aktif(),
            ))
            // Token terikat perangkat hanya berlaku selama kepercayaan perangkatnya berlaku (fail closed).
            ->where(fn ($kueri) => $kueri->whereNull('perangkat_tepercaya_id')->orWhereIn(
                'perangkat_tepercaya_id',
                PerangkatTepercaya::query()->select('id')->where('user_id', $user->getKey())->aktif(),
            ));
    }
}
