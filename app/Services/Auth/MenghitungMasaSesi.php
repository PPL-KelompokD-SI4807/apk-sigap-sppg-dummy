<?php

namespace App\Services\Auth;

use App\Models\BrowserTepercaya;
use App\Models\PerangkatTepercaya;
use App\Models\User;
use Illuminate\Support\Carbon;
use Laravel\Sanctum\PersonalAccessToken;

/**
 * Kebijakan masa sesi: batas konfigurasi, idle, dan kedaluwarsa efektif.
 *
 * Diekstrak verbatim dari SesiService (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai SesiService dan urutan/logika di dalamnya tidak diubah.
 */
trait MenghitungMasaSesi
{
    public function batasAbsolutHari(): int
    {
        return self::jepit(config('kredensial.sesi.batas_absolut_hari'), self::MAKS_ABSOLUT_HARI_KERAS);
    }

    /**
     * Masa sesi bergeser untuk peran $user (hari). Peran biasa <= 90 dan <= batas absolut; Admin <= 30 dan
     * tidak pernah lebih panjang dari masa peran biasa.
     */
    public function masaHari(User $user): int
    {
        $biasa = min(
            self::jepit(config('kredensial.sesi.masa_hari'), self::MAKS_MASA_HARI_KERAS),
            $this->batasAbsolutHari(),
        );

        if (! $user->isAdmin()) {
            return $biasa;
        }

        return min(self::jepit(config('kredensial.sesi.masa_hari_admin'), self::MAKS_MASA_HARI_ADMIN_KERAS), $biasa);
    }

    public function maksSesi(): int
    {
        return self::jepit(config('kredensial.sesi.maks_per_pengguna'), self::MAKS_SESI_KERAS);
    }

    /** Maks sesi web per pengguna (Q2), terpisah dari maksSesi() Mini App. */
    public function maksSesiWeb(): int
    {
        return self::jepit(config('kredensial.sesi.maks_web_per_pengguna'), self::MAKS_SESI_WEB_KERAS);
    }

    /** Batas idle sesi web biasa (jam, Q3). */
    public function idleWebJam(): int
    {
        return self::jepit(config('kredensial.sesi.idle_web_jam'), self::IDLE_WEB_JAM_KERAS);
    }

    /** Token terkena batas idle: token web yang tidak dikecualikan. Sesi Mini App tidak pernah. */
    public function kenaIdle(PersonalAccessToken $token): bool
    {
        return self::tokenWeb($token) && ! $this->dikecualikanDariIdle($token);
    }

    /**
     * R04-3: sesi web yang terbit lewat browser tepercaya (personal_access_tokens.browser_tepercaya_id terisi)
     * dikecualikan dari idle, mengikuti 90 hari sliding dan tidak melewati `berlaku_sampai` browser itu (jepit lewat
     * terbitkanWeb/catatPemakaian/batasAkhir, diperiksa ulang di validasiToken). Padanan SQL: hanyaBerlaku().
     */
    protected function dikecualikanDariIdle(PersonalAccessToken $token): bool
    {
        return self::tokenWeb($token) && $token->getAttribute('browser_tepercaya_id') !== null;
    }

    /** Jeda tulis last_used_at/expires_at per token: token web <= 15 menit; Mini App tetap config. */
    private function jedaTulisMenit(PersonalAccessToken $token): int
    {
        if (! self::tokenWeb($token)) {
            return $this->jedaPerpanjangMenit();
        }

        return min(
            $this->jedaPerpanjangMenit(),
            self::jepit(config('kredensial.sesi.jeda_tulis_web_menit'), self::JEDA_TULIS_WEB_MENIT_KERAS),
        );
    }

    /** Nilai config kosong -> batas keras; selain itu dijepit ke [1, batas keras] (hanya bisa mengetatkan). */
    private static function jepit(mixed $nilai, int $kerasMaks): int
    {
        return $nilai === null || $nilai === '' ? $kerasMaks : min($kerasMaks, max(1, (int) $nilai));
    }

    private function jedaPerpanjangMenit(): int
    {
        return max(1, (int) config('kredensial.sesi.perpanjang_tiap_menit', 60));
    }

    /** Batas absolut sesi: waktu login (created_at) + batasAbsolutHari(). */
    public function batasAbsolut(PersonalAccessToken $token): Carbon
    {
        // created_at kosong (baris tidak wajar): anggap sudah lewat (fail closed).
        $dibuatPada = $token->created_at;

        return $dibuatPada === null ? now()->subSecond() : $dibuatPada->copy()->addDays($this->batasAbsolutHari());
    }

    /**
     * Akhir browser tepercaya (R04-3) tempat sesi web terbit; null bila token tidak terikat browser. Browser hilang,
     * milik akun lain, atau sudah dicabut: sekarang (fail closed, sesi berakhir).
     */
    public function browserSampai(PersonalAccessToken $token, User $user): ?Carbon
    {
        $id = $token->getAttribute('browser_tepercaya_id');

        if ($id === null) {
            return null;
        }

        $browser = BrowserTepercaya::query()->where('user_id', $user->getKey())->whereKey($id)->first();

        // Dicabut/hilang: satu detik lalu, sehingga isPast() benar pada detik yang sama (fail closed).
        return $browser === null || $browser->dicabut_at !== null ? now()->subSecond() : $browser->berlaku_sampai->copy();
    }

    /**
     * Akhir kepercayaan perangkat tempat token terikat; null bila token tidak terikat perangkat. Perangkat hilang
     * atau sudah dicabut: sekarang (fail closed, token berakhir).
     */
    public function perangkatSampai(PersonalAccessToken $token, User $user): ?Carbon
    {
        $id = $token->getAttribute('perangkat_tepercaya_id');

        if ($id === null) {
            return null;
        }

        $perangkat = PerangkatTepercaya::query()->where('user_id', $user->getKey())->whereKey($id)->first();

        return $perangkat === null || $perangkat->dicabut_at !== null ? now() : $perangkat->berlakuSampai();
    }

    /**
     * Saat token efektif berakhir = min(expires_at, pemakaian terakhir + masaHari, batas absolut).
     * Token lama tanpa expires_at mendapat batas dari last_used_at/created_at (tidak abadi), dan penurunan
     * config langsung berlaku untuk token yang sudah beredar.
     */
    public function kedaluwarsaEfektif(PersonalAccessToken $token, User $user): Carbon
    {
        $batas = $this->batasAbsolut($token);
        $dasar = $token->last_used_at ?? $token->created_at;

        if ($dasar !== null) {
            $batas = $batas->min($dasar->copy()->addDays($this->masaHari($user)));

            if ($this->kenaIdle($token)) {
                $batas = $batas->min($dasar->copy()->addHours($this->idleWebJam()));
            }
        }

        return $token->expires_at === null ? $batas : $batas->min($token->expires_at);
    }
}
