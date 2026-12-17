<?php

namespace App\Services\Perjalanan;

use App\Enums\StatusPerjalanan;
use App\Events\PerjalananTiba;
use App\Models\NotifikasiPerjalanan;
use Carbon\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Transisi status perjalanan sesuai aturan StatusPerjalanan::bolehKe(). Tiba memancarkan PerjalananTiba. */
final class PengubahStatusPerjalanan
{
    public function __construct(private readonly string $zona) {}

    public function ubah(NotifikasiPerjalanan $notifikasi, StatusPerjalanan $tujuan, ?string $alasan = null): NotifikasiPerjalanan
    {
        return DB::transaction(function () use ($notifikasi, $tujuan, $alasan) {
            $notifikasi = NotifikasiPerjalanan::query()->whereKey($notifikasi->getKey())->lockForUpdate()->firstOrFail();
            $alasan = $this->validasiTransisi($notifikasi->status_perjalanan, $tujuan, $alasan);
            $this->terapkan($notifikasi, $tujuan, $alasan);
            $notifikasi->save();

            if ($tujuan === StatusPerjalanan::Tiba) {
                event(PerjalananTiba::dari($notifikasi));
            }

            return $notifikasi;
        });
    }

    /** @throws ValidationException */
    private function validasiTransisi(StatusPerjalanan $asal, StatusPerjalanan $tujuan, ?string $alasan): ?string
    {
        if (! $asal->bolehKe($tujuan)) {
            throw ValidationException::withMessages([
                'status' => ["Status perjalanan tidak dapat diubah dari {$asal->label()} ke {$tujuan->label()}."],
            ]);
        }

        $alasan = $alasan === null ? null : trim($alasan);

        if ($tujuan === StatusPerjalanan::Dibatalkan && ($alasan === null || $alasan === '')) {
            throw ValidationException::withMessages(['alasan' => ['Alasan pembatalan wajib diisi.']]);
        }

        return $alasan;
    }

    private function terapkan(NotifikasiPerjalanan $notifikasi, StatusPerjalanan $tujuan, ?string $alasan): void
    {
        $notifikasi->status_perjalanan = $tujuan;

        if ($tujuan === StatusPerjalanan::Tiba) {
            $notifikasi->waktu_tiba = Carbon::now($this->zona);
        } elseif ($tujuan === StatusPerjalanan::Dibatalkan) {
            $notifikasi->waktu_dibatalkan = Carbon::now($this->zona);
            $notifikasi->alasan_batal = $alasan;
        }
    }
}
