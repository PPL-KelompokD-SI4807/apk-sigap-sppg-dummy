<?php

namespace App\Services\Telegram\Bot;

use App\Enums\Role;
use App\Models\User;
use App\Services\Ai\ActingUser;
use App\Services\Auth\SesiService;
use App\Services\Telegram\Bot\Layar\KonteksLayar;
use App\Services\Telegram\Bot\Layar\LayarBaca;
use App\Support\SppgAktif;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\RateLimiter;

/**
 * Pembuka layar baca Bot (R-02 v2) untuk callback `n1` dan perintah pintasan. Hak dihitung ULANG di sini
 * pada setiap pemanggilan; token/perintah hanya menunjuk layar dan SPPG yang diminta.
 *
 * Urutan (pemanggil sudah memuat ulang pengguna dari basis data):
 *   a. pengguna aktif + SesiService::punyaSesiPenuh (diperiksa lagi walau pemanggil sudah memeriksa);
 *   b. layar terdaftar;
 *   c. hak RBAC peran SAAT INI dari config/rbac.php sesuai LayarBaca::hak() (bukan dari layar);
 *   d. SPPG efektif: peran satu-SPPG = users.sppg_id (SPPG lain di token -> ditolak); investor = pivot
 *      investor_sppg (SppgAktif::untuk); admin = SPPG ada & belum dihapus (SppgAktif::untukBacaAdmin, baca-saja);
 *      layar data tanpa SPPG efektif tidak pernah dirender;
 *   e. jeda per pengguna per layar (layar berat);
 *   f. di dalam ActingUser + konteks SPPG: BotLayarRegistry::layarBolehDibuka (hak RBAC + tampilUntuk + LayarBaca::izinkan,
 *      gerbang yang sama dengan penyaring tombol beranda), lalu render.
 */
class BotNavigasi
{
    public function __construct(
        private readonly SesiService $sesi,
        private readonly BotLayarRegistry $registry,
    ) {}

    /** Instance scoped (per permintaan/job) diambil saat dipakai, bukan disimpan. */
    private function sppgAktif(): SppgAktif
    {
        return app(SppgAktif::class);
    }

    public function buka(User $user, string $layarId, ?int $sppgDiminta, KonteksLayar $konteks): BotNavHasil
    {
        $hasil = $this->periksaDanRender($user, $layarId, $sppgDiminta, $konteks);

        Log::info('bot.nav', [
            'layar' => $layarId,
            'hasil' => $hasil->status,
            'user_id' => (int) $user->getKey(),
            'sppg_id' => $sppgDiminta,
        ]);

        return $hasil;
    }

    private function periksaDanRender(User $user, string $layarId, ?int $sppgDiminta, KonteksLayar $konteks): BotNavHasil
    {
        [$layar, $konteks, $gagal] = $this->layarTervalidasi($user, $layarId, $konteks);

        if ($gagal !== null) {
            return $gagal;
        }

        /** @var LayarBaca $layar */
        // d. SPPG efektif.
        [$sppgId, $bisaMemilih, $ditolak] = $this->sppgEfektif($user, $sppgDiminta);

        if ($ditolak) {
            return BotNavHasil::gagal(BotNavHasil::TIDAK_BERHAK);
        }

        $perluSppg = $layar->hak() !== LayarBaca::HAK_SESI || $layar->butuhSppg();

        if ($perluSppg && $sppgId === null) {
            return BotNavHasil::gagal($bisaMemilih ? BotNavHasil::PILIH_SPPG : BotNavHasil::TIDAK_BERHAK);
        }

        // e. Jeda layar berat.
        if ($this->jedaTerlampaui($user, $layar)) {
            return BotNavHasil::gagal(BotNavHasil::TERLALU_CEPAT);
        }

        // f. Policy + render dalam konteks pengguna dan SPPG.
        $jalankan = function () use ($user, $layar, $sppgId, $konteks): BotNavHasil {
            if (! BotLayarRegistry::layarBolehDibuka($user, $layar, $sppgId)) {
                return BotNavHasil::gagal(BotNavHasil::TIDAK_BERHAK);
            }

            return BotNavHasil::ok($layar->render($user, $sppgId, $konteks));
        };

        return $this->jalankanDalamKonteks($user, $sppgId, $jalankan);
    }

    /**
     * Pemeriksaan awal: sesi penuh, layar terdaftar (id dapat berakhiran 2-4 = halaman ke-2..4 dari
     * layar dasar), dan hak RBAC peran saat ini.
     *
     * @return array{?LayarBaca, KonteksLayar, ?BotNavHasil} [layar, konteks, hasil gagal]
     */
    private function layarTervalidasi(User $user, string $layarId, KonteksLayar $konteks): array
    {
        if (! $user->canAuthenticate() || ! $this->sesi->punyaSesiPenuh($user)) {
            return [null, $konteks, BotNavHasil::gagal(BotNavHasil::TANPA_SESI)];
        }

        [$dasar, $halaman] = BotLayarRegistry::pecahId($layarId);
        $layar = $this->registry->cari($dasar);
        $konteks = $halaman > 0 ? $konteks->denganHalaman($halaman) : $konteks;

        if ($layar === null) {
            return [null, $konteks, BotNavHasil::gagal(BotNavHasil::TIDAK_TERSEDIA)];
        }

        if (! BotLayarRegistry::hakRbac($user, $layar->modul(), $layar->hak())) {
            return [null, $konteks, BotNavHasil::gagal(BotNavHasil::TIDAK_BERHAK)];
        }

        return [$layar, $konteks, null];
    }

    /**
     * SPPG efektif menurut peran: admin bebas memilih, investor dari pivot, peran satu-SPPG terkunci
     * pada users.sppg_id (SPPG lain di token ditolak).
     *
     * @return array{?int, bool, bool} [sppgId, bisaMemilih, ditolak]
     */
    private function sppgEfektif(User $user, ?int $sppgDiminta): array
    {
        if ($user->isAdmin()) {
            return [$sppgDiminta, true, false];
        }

        if ($user->role === Role::Investor) {
            $this->sppgAktif()->segarkanMilik($user);
            $milik = $this->sppgAktif()->milik($user);

            return [$sppgDiminta ?? (count($milik) === 1 ? $milik[0] : null), count($milik) > 1, false];
        }

        $sendiri = $user->sppg_id === null ? null : (int) $user->sppg_id;

        // Peran satu-SPPG tidak pernah berpindah SPPG lewat token.
        return [$sendiri, false, $sppgDiminta !== null && $sppgDiminta !== $sendiri];
    }

    private function jedaTerlampaui(User $user, LayarBaca $layar): bool
    {
        $jeda = $layar->jedaDetik();

        return $jeda > 0 && ! RateLimiter::attempt('tg:nav:'.(int) $user->getKey().':'.$layar->id(), 1, fn () => true, $jeda);
    }

    private function jalankanDalamKonteks(User $user, ?int $sppgId, \Closure $jalankan): BotNavHasil
    {
        try {
            return ActingUser::run($user, fn (): BotNavHasil => match (true) {
                $sppgId === null => $jalankan(),
                $user->isAdmin() => $this->sppgAktif()->untukBacaAdmin($user, $sppgId, $jalankan),
                default => $this->sppgAktif()->untuk($user, $sppgId, $jalankan),
            });
        } catch (AuthorizationException) {
            return BotNavHasil::gagal(BotNavHasil::TIDAK_BERHAK);
        }
    }
}
