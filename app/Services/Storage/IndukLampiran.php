<?php

namespace App\Services\Storage;

use App\Models\Lampiran;
use Illuminate\Database\Eloquent\Model;

/** Resolusi record induk lampiran lewat allowlist config('unggahan.modul'). */
final class IndukLampiran
{
    /**
     * Record induk lampiran bila jenisnya ada di allowlist. Dimuat lewat query model
     * (SppgScope aktif; induk terhapus lunak = null) -> pemanggil memberi 404.
     */
    public function induk(Lampiran $lampiran): ?Model
    {
        $kelas = $this->kelasInduk($lampiran);

        if ($kelas === null) {
            return null;
        }

        $induk = $kelas::query()->find($lampiran->lampiranable_id);

        return $induk instanceof Model && (int) $induk->getAttribute('sppg_id') === (int) $lampiran->sppg_id ? $induk : null;
    }

    /** Slug modul allowlist untuk kelas/morph type, atau null. */
    public function slugModul(string $tipe): ?string
    {
        foreach ((array) config('unggahan.modul', []) as $slug => $def) {
            $kelas = $def['model'] ?? null;

            if (is_string($kelas) && ($kelas === $tipe || (new $kelas)->getMorphClass() === $tipe)) {
                return (string) $slug;
            }
        }

        return null;
    }

    /** @return class-string<Model>|null */
    private function kelasInduk(Lampiran $lampiran): ?string
    {
        if ($lampiran->lampiranable_type === null || $lampiran->lampiranable_id === null) {
            return null;
        }

        $slug = $this->slugModul($lampiran->lampiranable_type);

        return $slug === null ? null : config("unggahan.modul.{$slug}.model");
    }
}
