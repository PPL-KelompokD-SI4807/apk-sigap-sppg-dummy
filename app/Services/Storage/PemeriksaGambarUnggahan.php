<?php

namespace App\Services\Storage;

use ErrorException;
use finfo;
use Illuminate\Http\UploadedFile;

/**
 * Pemeriksaan isi berkas unggahan sebelum disimpan (NFR-06):
 *  1. Unggahan PHP sah (is_uploaded_file/isValid), ukuran AKTUAL 1 B .. maks_byte.
 *  2. Jenis dari ISI: finfo(buffer) + tanda tangan byte (magic) + getimagesizefromstring harus
 *     sepakat dan termasuk allowlist (JPEG/PNG/WEBP). Ekstensi & MIME klien diabaikan.
 *  3. Dimensi > 0, sisi terpanjang <= maks_sisi_input_px, piksel <= maks_piksel.
 *  4. Pola polyglot (kode PHP/HTML/skrip/PDF/ZIP di mana pun dalam berkas) ditolak.
 *  5. Encode ulang via GD (buang EXIF/metadata/payload, perkecil ke 1600 px); tanpa GD -> mode ketat.
 */
final class PemeriksaGambarUnggahan
{
    /** Pola berbahaya yang menandakan polyglot / payload tersisip (dicari case-insensitive). */
    private const POLA_POLYGLOT = [
        '/<\?php/i',
        // Short echo PHP ("<?=$x", "<?=system("); "<?=" saja terlalu sering muncul acak di data terkompresi.
        '/<\?=\s*(\$[a-z_]|[a-z_]\w*\s*\()/i',
        '/<script[\s>\/]/i',
        '/<html[\s>]/i',
        '/<body[\s>]/i',
        '/<iframe[\s>]/i',
        '/<svg[\s>]/i',
        '/<!doctype\s/i',
        '/javascript:/i',
        '/__halt_compiler/i',
        '/%PDF-\d/',
        '/PK\x03\x04[\x0A\x14\x2D]\x00/',
    ];

    private const TANDA_TANGAN = [
        'image/jpeg' => "\xFF\xD8\xFF",
        'image/png' => "\x89PNG\r\n\x1A\n",
    ];

    private readonly PemrosesGambar $pemrosesKetat;

    public function __construct(private readonly ?PemrosesGambar $pemroses = null)
    {
        $this->pemrosesKetat = new KetatPemrosesGambar;
    }

    /** @throws BerkasDitolak */
    public function periksa(UploadedFile $berkas): GambarSiap
    {
        $isi = $this->bacaUnggahan($berkas);
        $mime = $this->deteksiMime($isi);
        [$lebar, $tinggi] = $this->periksaDimensi($isi, $mime);
        $this->tolakPolyglot($isi);

        $pemroses = $this->pemroses
            ?? (GdPemrosesGambar::mendukung($mime) ? new GdPemrosesGambar : $this->pemrosesKetat);

        $hasil = $pemroses->proses($isi, $mime, $lebar, $tinggi);

        if ($hasil->ukuran === 0 || $this->deteksiMime($hasil->isi) !== $mime) {
            throw new BerkasDitolak('Gambar gagal diproses ulang.');
        }

        return $hasil;
    }

    /** @throws BerkasDitolak */
    private function bacaUnggahan(UploadedFile $berkas): string
    {
        $jalur = $this->jalurUnggahan($berkas);
        $maks = (int) config('unggahan.maks_byte', 5 * 1024 * 1024);
        [$isi, $ukuran] = $this->isiUnggahan($jalur, $maks);

        if ($isi === false || strlen($isi) !== $ukuran) {
            throw new BerkasDitolak('Berkas tidak dapat dibaca.');
        }

        return $isi;
    }

    /** @throws BerkasDitolak */
    private function jalurUnggahan(UploadedFile $berkas): string
    {
        if (! $berkas->isValid()) {
            throw new BerkasDitolak('Berkas gagal diunggah. Coba lagi.');
        }

        $jalur = $berkas->getRealPath();

        if ($jalur === false || ! is_file($jalur) || is_link($jalur)) {
            throw new BerkasDitolak('Berkas gagal diunggah. Coba lagi.');
        }

        return $jalur;
    }

    /**
     * @return array{0: string|false, 1: int}
     *
     * @throws BerkasDitolak
     */
    private function isiUnggahan(string $jalur, int $maks): array
    {
        try {
            $ukuran = filesize($jalur);

            if ($ukuran === false || $ukuran === 0) {
                throw new BerkasDitolak('Berkas kosong (0 byte).');
            }

            if ($ukuran > $maks) {
                throw new BerkasDitolak(sprintf('Ukuran berkas maksimal %d MB.', intdiv($maks, 1024 * 1024)));
            }

            return [file_get_contents($jalur, false, null, 0, $maks + 1), $ukuran];
        } catch (ErrorException) {
            // Berkas sementara bisa tidak tersedia lagi setelah pemeriksaan ukuran.
            throw new BerkasDitolak('Berkas tidak dapat dibaca.');
        }
    }

    /** @throws BerkasDitolak */
    private function deteksiMime(string $isi): string
    {
        $finfo = (new finfo(FILEINFO_MIME_TYPE))->buffer($isi);
        $diizinkan = (array) config('unggahan.mime', []);

        if (! is_string($finfo) || ! array_key_exists($finfo, $diizinkan)) {
            throw new BerkasDitolak('Hanya gambar JPEG, PNG, atau WebP yang diizinkan.');
        }

        $cocok = $finfo === 'image/webp'
            ? strlen($isi) >= 12 && substr($isi, 0, 4) === 'RIFF' && substr($isi, 8, 4) === 'WEBP'
            : str_starts_with($isi, self::TANDA_TANGAN[$finfo]);

        if (! $cocok) {
            throw new BerkasDitolak('Isi berkas tidak sesuai jenis gambar.');
        }

        return $finfo;
    }

    /**
     * @return array{0: int, 1: int}
     *
     * @throws BerkasDitolak
     */
    private function periksaDimensi(string $isi, string $mime): array
    {
        $info = @getimagesizefromstring($isi);

        if ($info === false || ($info['mime'] ?? null) !== $mime) {
            throw new BerkasDitolak('Isi berkas tidak sesuai jenis gambar.');
        }

        $lebar = (int) $info[0];
        $tinggi = (int) $info[1];
        $maksSisi = (int) config('unggahan.maks_sisi_input_px', 8000);

        if ($lebar < 1 || $tinggi < 1) {
            throw new BerkasDitolak('Dimensi gambar tidak valid.');
        }

        if (max($lebar, $tinggi) > $maksSisi) {
            throw new BerkasDitolak("Sisi terpanjang gambar maksimal {$maksSisi} px.");
        }

        if ($lebar * $tinggi > (int) config('unggahan.maks_piksel', 30_000_000)) {
            throw new BerkasDitolak('Resolusi gambar terlalu besar.');
        }

        return [$lebar, $tinggi];
    }

    /** @throws BerkasDitolak */
    private function tolakPolyglot(string $isi): void
    {
        foreach (self::POLA_POLYGLOT as $pola) {
            if (preg_match($pola, $isi) === 1) {
                throw new BerkasDitolak('Berkas memuat konten tersembunyi yang tidak diizinkan.');
            }
        }
    }
}
