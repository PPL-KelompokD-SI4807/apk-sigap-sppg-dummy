<?php

namespace App\Services\Storage;

use App\Models\User;
use InvalidArgumentException;

/** Slug modul + kategori lampiran (dari KODE/allowlist, bukan input mentah). */
final class KlasifikasiLampiran
{
    public function __construct(
        public readonly string $modul,
        public readonly ?string $kategori = null,
    ) {}

    /** Slug/kategori menjadi segmen jalur disk: hanya pola aman yang diterima. */
    public function pastikanValid(): void
    {
        if (preg_match('/^[a-z0-9][a-z0-9-]{0,39}$/', $this->modul) !== 1) {
            throw new InvalidArgumentException('Slug modul unggahan tidak valid.');
        }

        if ($this->kategori !== null && preg_match('/^[a-z0-9_]{1,30}$/', $this->kategori) !== 1) {
            throw new InvalidArgumentException('Kategori lampiran tidak valid.');
        }
    }

    /**
     * Atribut baris lampirans yang sama untuk simpan terikat maupun tertunda.
     *
     * @return array<string, mixed>
     */
    public function atributDasar(GambarSiap $gambar, ?User $pengunggah): array
    {
        return [
            'uploaded_by' => $pengunggah?->getKey(),
            'modul' => $this->modul,
            'kategori' => $this->kategori,
            'mime' => $gambar->mime,
            'ukuran' => $gambar->ukuran,
            'sha256' => $gambar->sha256,
        ];
    }
}
