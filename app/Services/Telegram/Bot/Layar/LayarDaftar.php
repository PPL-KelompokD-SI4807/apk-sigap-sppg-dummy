<?php

namespace App\Services\Telegram\Bot\Layar;

use App\Models\User;
use App\Services\Telegram\Bot\BotLayar;
use App\Services\Telegram\Bot\BotLayarService;
use Closure;

/**
 * Layar daftar generik (R02-B1) dari satu atau lebih SeksiDaftar: tiap seksi = satu tool baca katalog lewat
 * BotLayarService (RBAC, Policy, SPPG, penyamaran) dengan whitelist kolom. Seksi tunggal -> paginasi 5 baris
 * (maks. 4 halaman); beberapa seksi -> 5 baris pertama tiap seksi. Seksi yang tool-nya tidak tersedia bagi peran
 * ini (mis. jadwal produksi untuk relawan distribusi) dilewati; tanpa seksi tersedia -> layar tidak dapat dibuka.
 */
final class LayarDaftar extends LayarModulDasar
{
    /**
     * @param  list<SeksiDaftar>  $seksi
     * @param  (Closure(User, int, KonteksLayar, list<array<string, mixed>>): list<list<array<string, mixed>>>)|null  $aksi
     *                                                                                                                       tombol aksi tulis (PR-3) dari baris seksi PERTAMA yang sedang ditampilkan; pembangun wajib memeriksa hak sendiri
     */
    public function __construct(
        private readonly BotLayarService $layanan,
        private readonly string $id,
        private readonly string $modul,
        private readonly string $judul,
        private readonly array $seksi,
        private readonly ?string $rute = null,
        private readonly ?Closure $aksi = null,
    ) {}

    public function id(): string
    {
        return $this->id;
    }

    /** @return list<SeksiDaftar> */
    public function seksi(): array
    {
        return $this->seksi;
    }

    public function modul(): ?string
    {
        return $this->modul;
    }

    protected function judul(): string
    {
        return $this->judul;
    }

    protected function rute(): ?string
    {
        return $this->rute;
    }

    /** Minimal satu seksi tersedia (RBAC + unit + Policy viewAny milik tool) bagi pengguna saat ini. */
    public function izinkan(User $user, ?int $sppgId): bool
    {
        foreach ($this->seksi as $seksi) {
            if ($this->layanan->tersedia($user, $seksi->sumber)) {
                return true;
            }
        }

        return false;
    }

    public function render(User $user, ?int $sppgId, KonteksLayar $konteks): BotLayar
    {
        $konteks = $konteks->untuk($user, $sppgId);
        $berhalaman = count($this->seksi) === 1;
        $isi = [];
        $adaLagi = false;
        $barisPertama = null;

        foreach ($this->seksi as $seksi) {
            $hasil = $this->layanan->daftar($user, $seksi->sumber, $seksi->argumenUntuk($user), $seksi->kolom, $berhalaman ? $konteks->halaman : 0);
            $bagian = $seksi->isiDariHasil($hasil, $berhalaman);

            if ($bagian === null) {
                continue;
            }

            [$barisSeksi, $adaLagiSeksi, $baris] = $bagian;
            $barisPertama ??= $baris;
            $isi = [...$isi, ...$barisSeksi];
            $adaLagi = $adaLagi || $adaLagiSeksi;
        }

        if ($isi === []) {
            $isi[] = 'Tidak ada data yang dapat ditampilkan untuk peran Anda.';
        }

        $tombol = $this->tombolAksi($konteks, $barisPertama);

        return $this->susun($konteks, $isi, $berhalaman ? OpsiSusunLayar::berhalaman($adaLagi, $tombol) : OpsiSusunLayar::denganTombol($tombol));
    }

    /**
     * Tombol aksi tulis dari baris seksi pertama yang ditampilkan (pembangun memeriksa haknya sendiri).
     *
     * @param  list<array<string, mixed>>|null  $barisPertama
     * @return list<list<array<string, mixed>>>
     */
    private function tombolAksi(KonteksLayar $konteks, ?array $barisPertama): array
    {
        if ($this->aksi === null || $konteks->user === null || $konteks->sppgId === null || $barisPertama === null || $barisPertama === []) {
            return [];
        }

        return ($this->aksi)($konteks->user, $konteks->sppgId, $konteks, $barisPertama);
    }
}
