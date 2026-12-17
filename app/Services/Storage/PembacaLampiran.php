<?php

namespace App\Services\Storage;

use App\Models\Lampiran;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

/** Pembacaan isi lampiran tersimpan dengan pemeriksaan jalur, MIME, dan sha256. */
final class PembacaLampiran
{
    /**
     * Baca isi lampiran untuk disajikan. Null bila jalur tidak sah, berkas hilang, MIME di luar
     * allowlist, atau hash tidak cocok (berkas diubah di luar aplikasi).
     */
    public function baca(Lampiran $lampiran): ?string
    {
        if (! $this->jalurSah($lampiran)) {
            Log::warning('Lampiran ditolak: jalur/MIME tidak sah.', ['lampiran_id' => $lampiran->id]);

            return null;
        }

        $isi = $this->isiTersimpan($lampiran);

        if ($isi === null) {
            return null;
        }

        if (! $this->hashSah($lampiran, $isi)) {
            Log::warning('Lampiran ditolak: sha256 tidak cocok.', ['lampiran_id' => $lampiran->id]);

            return null;
        }

        return $isi;
    }

    /** Jalur tersimpan harus persis pola uploads/{sppg_id}/{modul}/{uuid}.{ext dari MIME}. */
    private function jalurSah(Lampiran $lampiran): bool
    {
        $ext = config('unggahan.mime.'.$lampiran->mime);
        $pola = sprintf('#^uploads/%d/[a-z0-9][a-z0-9-]{0,39}/[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\.%s$#', (int) $lampiran->sppg_id, preg_quote((string) $ext, '#'));

        return is_string($ext) && preg_match($pola, (string) $lampiran->path) === 1;
    }

    private function isiTersimpan(Lampiran $lampiran): ?string
    {
        $disk = $this->disk();

        return $disk->exists((string) $lampiran->path) ? (string) $disk->get((string) $lampiran->path) : null;
    }

    private function hashSah(Lampiran $lampiran, string $isi): bool
    {
        return $lampiran->sha256 === null || hash_equals((string) $lampiran->sha256, hash('sha256', $isi));
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('unggahan.disk', 'uploads'));
    }
}
