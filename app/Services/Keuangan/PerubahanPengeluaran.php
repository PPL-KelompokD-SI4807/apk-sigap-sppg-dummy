<?php

namespace App\Services\Keuangan;

use App\Services\Storage\GambarSiap;

/** Isi perubahan pengeluaran: data tervalidasi, versi kunci optimistik, nota baru opsional. */
final class PerubahanPengeluaran
{
    /** @var array<string, mixed> */
    public readonly array $data;

    public readonly int $versi;

    public readonly ?GambarSiap $nota;

    /** @param array<string, mixed> $data hasil validasi UpdatePengeluaranRequest (key yang dikirim) */
    public function __construct(array $data, int $versi, ?GambarSiap $nota = null)
    {
        $this->data = $data;
        $this->versi = $versi;
        $this->nota = $nota;
    }
}
