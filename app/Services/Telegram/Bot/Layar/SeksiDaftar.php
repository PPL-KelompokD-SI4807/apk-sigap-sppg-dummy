<?php

namespace App\Services\Telegram\Bot\Layar;

use App\Models\User;
use App\Services\Telegram\TelegramBotService;
use Closure;

/**
 * Satu seksi daftar pada layar baca: sumber tool baca katalog, argumen (dibangun server), whitelist kolom tampil,
 * dan pemformat satu baris (menerima HANYA kolom whitelist, mengembalikan teks biasa yang di-escape layar).
 */
final class SeksiDaftar
{
    /**
     * @param  string  $sumber  kunci ResourceSpec katalog (mis. 'bahan_baku' -> cari_bahan_baku)
     * @param  list<string>  $kolom  whitelist kolom tampil
     * @param  Closure(array<string, mixed>): string  $format
     * @param  array<string, mixed>|Closure(User): array<string, mixed>  $argumen
     */
    public function __construct(
        public readonly string $sumber,
        public readonly string $judul,
        public readonly array $kolom,
        public readonly Closure $format,
        public readonly array|Closure $argumen = [],
        public readonly ?string $kosong = null,
    ) {}

    /** @return array<string, mixed> */
    public function argumenUntuk(User $user): array
    {
        return $this->argumen instanceof Closure ? ($this->argumen)($user) : $this->argumen;
    }

    /**
     * Isi seksi ini dari hasil tool baca: baris teks ter-escape, ada-tidaknya halaman berikutnya, dan
     * baris mentah (untuk tombol aksi). $berhalaman = layar satu seksi berhalaman; selain itu judul
     * seksi ditampilkan. Null bila hasil null (tool tidak tersedia bagi peran ini).
     *
     * @param  array{baris: list<array<string, mixed>>, ada_lagi: bool}|null  $hasil
     * @return array{list<string>, bool, list<array<string, mixed>>}|null
     */
    public function isiDariHasil(?array $hasil, bool $berhalaman): ?array
    {
        if ($hasil === null) {
            return null;
        }

        $isi = $berhalaman ? [] : ["\n<b>".TelegramBotService::escapeHtml($this->judul).'</b>'];

        if ($hasil['baris'] === []) {
            $isi[] = TelegramBotService::escapeHtml($this->kosong ?? 'Tidak ada data.');
        }

        foreach ($hasil['baris'] as $baris) {
            $isi[] = '- '.TelegramBotService::escapeHtml(($this->format)($baris));
        }

        if ($hasil['ada_lagi'] && ! $berhalaman) {
            $isi[] = '<i>Masih ada data lain. Lihat di Mini App.</i>';
        }

        return [$isi, $hasil['ada_lagi'], $hasil['baris']];
    }
}
