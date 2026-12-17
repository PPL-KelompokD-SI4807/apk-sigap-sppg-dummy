<?php

namespace Tests\Support;

use OutOfBoundsException;
use UnexpectedValueException;

/**
 * Pembungkus array respons JSON untuk tes: membaca nilai bersarang lewat jalur kunci
 * ($data->nilai('anggaran', 'persen')) alih-alih rantai akses array di setiap asersi.
 * Kunci yang hilang melempar pengecualian agar kegagalan tes menunjuk jalur yang salah,
 * bukan sekadar peringatan "undefined array key" lalu nilai null.
 */
final class DataUji
{
    /** @param array<string|int, mixed> $data */
    public function __construct(private readonly array $data) {}

    public function nilai(string|int ...$jalur): mixed
    {
        $nilai = $this->data;

        foreach ($jalur as $kunci) {
            if (! is_array($nilai) || ! array_key_exists($kunci, $nilai)) {
                throw new OutOfBoundsException('Jalur data uji tidak ditemukan: '.implode('.', $jalur));
            }

            $nilai = $nilai[$kunci];
        }

        return $nilai;
    }

    /** Seperti nilai(), tetapi mengembalikan $bawaan bila jalurnya tidak ada. */
    public function nilaiAtau(mixed $bawaan, string|int ...$jalur): mixed
    {
        try {
            return $this->nilai(...$jalur);
        } catch (OutOfBoundsException) {
            return $bawaan;
        }
    }

    /** Bagian bersarang sebagai DataUji baru, untuk asersi lanjutan pada sub-array yang sama. */
    public function bagian(string|int ...$jalur): self
    {
        $nilai = $this->nilai(...$jalur);

        if (! is_array($nilai)) {
            throw new UnexpectedValueException('Bagian data uji bukan array: '.implode('.', $jalur));
        }

        return new self($nilai);
    }
}
