<?php

namespace App\Services\Rekap;

use Carbon\Carbon;

/** Isi snapshot rekap yang disimpan: tanggal, ringkasan terhitung, dan opsi penyusunan. */
final class SnapshotRekap
{
    public readonly Carbon $tanggal;

    /** @var array<string, mixed> */
    public readonly array $ringkasan;

    public readonly OpsiSusunRekap $opsi;

    /** @param array<string, mixed> $ringkasan */
    public function __construct(Carbon $tanggal, array $ringkasan, OpsiSusunRekap $opsi)
    {
        $this->tanggal = $tanggal;
        $this->ringkasan = $ringkasan;
        $this->opsi = $opsi;
    }

    public function idPenyusun(): int|string|null
    {
        return $this->opsi->oleh?->getKey();
    }
}
