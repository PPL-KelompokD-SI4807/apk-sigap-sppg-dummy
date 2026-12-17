<?php

namespace App\Services\Telegram\Bot\Layar;

/**
 * Opsi kerangka layar baca (LayarModulDasar::susun): paginasi, tombol tambahan di atas kaki navigasi,
 * dan tampil/tidaknya nama SPPG terpilih pada judul. Dibangun lewat pabrik bernama agar maksud tiap
 * pemanggilan terbaca tanpa daftar argumen boolean posisional.
 */
final class OpsiSusunLayar
{
    /** Layar punya paginasi (halaman dari KonteksLayar::$halaman). */
    public bool $berhalaman = false;

    /** Ada halaman berikutnya sesudah halaman ini. */
    public bool $adaLagi = false;

    /** @var list<list<array<string, mixed>>> tombol tambahan di atas paginasi dan kaki */
    public array $barisTombol = [];

    /** Tampilkan nama SPPG terpilih pada judul. */
    public bool $namaSppg = true;

    private function __construct() {}

    public static function dasar(): self
    {
        return new self;
    }

    /** @param list<list<array<string, mixed>>> $barisTombol */
    public static function berhalaman(bool $adaLagi, array $barisTombol = [], bool $namaSppg = true): self
    {
        $opsi = new self;
        $opsi->berhalaman = true;
        $opsi->adaLagi = $adaLagi;
        $opsi->barisTombol = $barisTombol;
        $opsi->namaSppg = $namaSppg;

        return $opsi;
    }

    /** @param list<list<array<string, mixed>>> $barisTombol */
    public static function denganTombol(array $barisTombol, bool $namaSppg = true): self
    {
        $opsi = new self;
        $opsi->barisTombol = $barisTombol;
        $opsi->namaSppg = $namaSppg;

        return $opsi;
    }

    public static function tanpaNamaSppg(): self
    {
        $opsi = new self;
        $opsi->namaSppg = false;

        return $opsi;
    }
}
