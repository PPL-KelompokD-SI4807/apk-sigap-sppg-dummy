<?php

namespace App\Services\Ai\Llm;

/** Balasan untuk pengguna Telegram per kategori galat LLM (teks polos, selalu mengarahkan ke formulir manual). */
final class PesanRamahLlm
{
    public static function dariKategori(string $category): string
    {
        return match ($category) {
            LlmException::KONFIGURASI => 'Agen AI belum siap digunakan (konfigurasi). Hubungi Admin SPPG; sementara itu silakan isi lewat formulir di Mini App.',
            LlmException::KUOTA => 'Kuota Agen AI sedang habis. Silakan isi lewat formulir di Mini App atau coba lagi nanti.',
            LlmException::TERLALU_BESAR => 'Permintaan terlalu besar untuk diproses Agen AI sekaligus. Kirim satu nota/data per pesan atau persingkat pesan, atau isi lewat formulir di Mini App.',
            // 429 penyedia / pelindung token per menit: tidak diulang otomatis (hemat kuota TPM).
            LlmException::SIBUK => 'Sedang ramai, coba lagi sekitar 1 menit. Bila mendesak, isi lewat formulir di Mini App.',
            LlmException::GAMBAR_TIDAK_DIDUKUNG => 'Membaca foto belum didukung. Silakan ketik isinya atau isi lewat formulir di Mini App.',
            LlmException::VISION_TIDAK_TERSEDIA => 'Membaca foto sedang tidak tersedia. Silakan ketik isi nota/surat jalan, atau isi lewat formulir di Mini App.',
            LlmException::GAMBAR_GAGAL => 'Foto tidak dapat dibaca Agen AI. Silakan ketik isinya atau isi lewat formulir di Mini App.',
            LlmException::GAMBAR_BURAM => 'Foto buram atau tulisannya tidak terbaca. Foto ulang lebih dekat dengan cahaya cukup, ketik isinya, atau isi lewat formulir di Mini App.',
            LlmException::BUKAN_DOKUMEN => 'Foto ini tidak terlihat seperti nota atau surat jalan. Kirim foto nota/surat jalan, tambahkan keterangan apa yang ingin dicatat, atau isi lewat formulir di Mini App.',
            LlmException::TOOL_GAGAL => 'Agen AI belum dapat menyusun draf dari pesan ini. Coba tulis ulang lebih singkat (satu data per pesan) atau isi lewat formulir di Mini App.',
            default => 'Agen AI sedang tidak tersedia. Silakan isi lewat formulir di Mini App.',
        };
    }
}
