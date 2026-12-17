<?php

namespace App\Services\Ai\Foto;

use App\Models\User;
use App\Services\Ai\Referensi\JenisReferensi;
use App\Services\Ai\Referensi\ResolverReferensi;
use App\Services\Pembelian\PembelianBahanService;
use Illuminate\Support\Facades\Validator;

/** Ekstraksi satu baris nota. ID master dan tool tujuan selalu ditentukan server. */
final class NotaPembelian
{
    public const TOOL = 'buat_pembelian_bahan';

    public const INSTRUKSI = <<<'PROMPT'
    Khusus nota pembelian dengan tepat satu baris barang, bila pemasok, tanggal, nama barang, jumlah, satuan, harga satuan dan total tercetak jelas, keluarkan satu objek JSON tanpa Markdown.
    Gunakan kolom jenis (nilai nota_pembelian), pemasok, tanggal (YYYY-MM-DD), barang (array satu objek dengan nama, jumlah, satuan, harga_satuan), dan total (total nota dalam rupiah). Angka berupa angka JSON tanpa pemisah ribuan. Jangan menebak nilai, menyalin ID atau menghitung angka yang hilang. Untuk dokumen lain, nota banyak barang atau data kurang lengkap, salin teks seperti biasa.
    PROMPT;

    /** Keterangan untuk aksi lain (mis. cek harga atau mutasi stok) tetap lewat agen biasa. */
    public static function sesuaiKeterangan(string $caption): bool
    {
        return $caption === '' || preg_match('/^(?:(?:tolong\s+)?(?:catat(?:kan)?|buat(?:kan)?(?:\s+dra(?:f|ft))?|siapkan\s+dra(?:f|ft))\s+)?(?:dari\s+)?(?:foto\s+)?(?:nota|pembelian(?:\s+bahan)?)(?:\s+ini)?[.!]?$/iu', $caption) === 1;
    }

    /** @return array<string, mixed>|false|null Argumen draf, false jika total berbeda, atau null untuk hasil lain. */
    public static function argumen(User $user, string $hasilBaca, bool $bolehSiapkanDraf): array|false|null
    {
        $nota = json_decode($hasilBaca, true, 8);
        if (! is_array($nota) || ($nota['jenis'] ?? null) !== 'nota_pembelian') {
            return null;
        }

        $validasi = Validator::make($nota, [
            'pemasok' => 'required|string|max:100',
            'tanggal' => 'required|date_format:Y-m-d',
            'barang' => 'required|array|list|size:1',
            'barang.0.nama' => 'required|string|max:100',
            'barang.0.satuan' => 'required|string|max:20',
            'barang.0.jumlah' => 'required|numeric|gt:0|decimal:0,3|max:999999999',
            'barang.0.harga_satuan' => 'required|numeric|gt:0|decimal:0,2|max:99999999999',
            'total' => 'required|numeric|gt:0|decimal:0,2',
        ]);
        if ($validasi->fails()) {
            return null;
        }

        $barang = $nota['barang'][0];
        $total = PembelianBahanService::hitungTotal((string) $barang['jumlah'], (string) $barang['harga_satuan']);
        if (bccomp($total, (string) $nota['total'], 2) !== 0) {
            return false;
        }

        if (! $bolehSiapkanDraf) {
            return null;
        }

        $resolver = app(ResolverReferensi::class);
        $bahan = $resolver->denganNama($user, JenisReferensi::bahanBaku(), ['nama' => $barang['nama']])->item;
        $pemasok = $resolver->denganNama($user, JenisReferensi::semua()['pemasok'], ['nama' => $nota['pemasok']])->item;
        if ($bahan === null || $pemasok === null
            || strcasecmp($bahan->nama, trim($barang['nama'])) !== 0
            || strcasecmp($pemasok->nama, trim($nota['pemasok'])) !== 0
            || strcasecmp($bahan->satuan ?? '', trim($barang['satuan'])) !== 0) {
            return null;
        }

        return [
            'bahan_baku_id' => $bahan->id,
            'pemasok_id' => $pemasok->id,
            'tanggal_beli' => $nota['tanggal'],
            'jumlah' => (float) $barang['jumlah'],
            'harga_satuan' => (float) $barang['harga_satuan'],
        ];
    }
}
