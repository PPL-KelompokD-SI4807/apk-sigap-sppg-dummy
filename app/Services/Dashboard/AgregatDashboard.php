<?php

namespace App\Services\Dashboard;

use App\Services\Telegram\Bot\Layar\FormatLayar;

/** Hitung agregat hanya dari daftar yang tersedia bagi pemilik dashboard. */
final class AgregatDashboard
{
    /**
     * Jumlahkan kolom numerik $kolom hanya bila daftar memuat SEMUA baris ($total); daftar dashboard dibatasi sehingga
     * penjumlahan sebagian akan menyesatkan (dikembalikan null = baris dilewati).
     */
    public static function jumlahLengkap(mixed $items, int $total, string $kolom): int|float|null
    {
        if (! is_array($items) || count($items) !== $total) {
            return null;
        }

        return array_sum(array_map(fn (mixed $i) => is_array($i) && is_numeric($i[$kolom] ?? null) ? $i[$kolom] : 0, $items));
    }

    /**
     * "1 selesai, 1 dimasak" dari daftar bersatus (label baku), hanya bila daftar lengkap; selain itu '-'.
     */
    public static function ringkasStatus(mixed $items, int $total, string $kolom): string
    {
        if (! is_array($items) || $items === [] || count($items) !== $total) {
            return $total === 0 ? 'belum ada jadwal' : '-';
        }

        $hitung = [];

        foreach ($items as $i) {
            $label = mb_strtolower(FormatLayar::label(is_array($i) ? ($i[$kolom] ?? null) : null));
            $hitung[$label] = ($hitung[$label] ?? 0) + 1;
        }

        return implode(', ', array_map(fn (string $label, int $n) => FormatLayar::angka($n).' '.$label, array_keys($hitung), $hitung));
    }

    /**
     * Ambil jumlah dari baris pertama di $daftar yang $kunci-nya sama dengan $nilai.
     */
    public static function jumlahUntuk(mixed $daftar, string $kunci, string $nilai): int|float
    {
        foreach (is_array($daftar) ? $daftar : [] as $baris) {
            if (is_array($baris) && ($baris[$kunci] ?? null) === $nilai) {
                return $baris['jumlah'] ?? 0;
            }
        }

        return 0;
    }
}
