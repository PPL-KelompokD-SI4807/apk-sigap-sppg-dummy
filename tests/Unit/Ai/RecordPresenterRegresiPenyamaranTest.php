<?php

namespace Tests\Unit\Ai;

use App\Services\Ai\Catalog\RecordPresenter;
use PHPUnit\Framework\TestCase;

/**
 * Pengaman regresi penyamaran teks bebas (#145): jalur redactPersonal ikut menyamarkan pemisah dan angka lain,
 * sedangkan teks biasa (angka pendek, nominal rupiah, jam, alamat) tetap utuh. Semua data contoh fiktif.
 */
class RecordPresenterRegresiPenyamaranTest extends TestCase
{
    public function test_jalur_redact_personal_juga_menyamarkan_pemisah_dan_angka_lain(): void
    {
        foreach (["NIK 3201\u{2022}0123\u{2022}4567\u{2022}8901", "hp 0812\u{2212}3456\u{2212}7890", 'hp ①②③④⑤⑥⑦⑧⑨⓪'] as $masukan) {
            $hasil = RecordPresenter::text(RecordPresenter::redactPersonal($masukan), RecordPresenter::MAX_TEXT_PERSONAL);

            $this->assertStringContainsString(RecordPresenter::REDACTED, $hasil);
            $this->assertDoesNotMatchRegularExpression('/\d{3}/', $hasil, "digit lolos: {$hasil}");
        }
    }

    public function test_teks_biasa_dengan_angka_pendek_dan_pemisah_unicode_tetap_utuh(): void
    {
        foreach ([
            'Langkah ① lalu ② dan ③',
            'Luas 25m² dan 3m³',
            'Rp 1.500.000 untuk 10 porsi',
            'Jam 07.30 - 08.00',
            'Menu: nasi · ayam · sayur',
            'Jl. Melati No. 12 RT 03/RW 05, Kel. Sukamaju, 40115',
        ] as $aman) {
            $this->assertSame($aman, RecordPresenter::redactContact($aman));
        }
    }
}
