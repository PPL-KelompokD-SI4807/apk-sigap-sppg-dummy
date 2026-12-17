<?php

namespace App\Services\Keuangan;

use App\Services\Storage\GambarSiap;

/** Isi perubahan pencairan: data tervalidasi + bukti baru opsional. */
final class PerubahanPencairan
{
    /** @param array<string, mixed> $data hasil validasi UpdatePencairanDanaRequest (key yang dikirim) */
    public function __construct(
        public readonly array $data,
        public readonly ?GambarSiap $bukti = null,
    ) {}
}
