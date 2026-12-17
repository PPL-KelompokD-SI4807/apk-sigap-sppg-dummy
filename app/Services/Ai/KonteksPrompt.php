<?php

namespace App\Services\Ai;

/**
 * Konteks tepercaya penyusunan prompt sistem satu pesan (IntentParser): tool yang ditawarkan,
 * penanda blok data, modul lain peran pengguna, dan catatan hak terkait dari server.
 *
 * Dibangun bertahap agar pemanggil hanya menyebut bagian yang relevan dengan pesannya.
 */
final class KonteksPrompt
{
    /** @var array{toolNames: list<string>, nonce: string, otherModules: list<string>, foto: bool, hakTerkait: list<string>, peran: string, sppg: string} */
    private array $isi;

    /**
     * @param  list<string>  $toolNames  tool yang ditawarkan pada pesan ini
     * @param  string  $nonce  penanda acak blok data pengguna dan hasil tool
     */
    private function __construct(array $toolNames, string $nonce)
    {
        $this->isi = [
            'toolNames' => $toolNames,
            'nonce' => $nonce,
            'otherModules' => [],
            'foto' => false,
            'hakTerkait' => [],
            'peran' => '',
            'sppg' => '',
        ];
    }

    /** @param list<string> $toolNames */
    public static function buat(array $toolNames, string $nonce): self
    {
        return new self($toolNames, $nonce);
    }

    /** @param list<string> $otherModules label modul hak peran yang tidak ditawarkan */
    public function denganModulLain(array $otherModules): self
    {
        $this->isi['otherModules'] = $otherModules;

        return $this;
    }

    /** Pesan foto: daftar modul lain tidak dikirim (tool foto sudah dipilih sistem). */
    public function denganFoto(bool $foto): self
    {
        $this->isi['foto'] = $foto;

        return $this;
    }

    /** @param list<string> $hakTerkait baris hak dari server untuk modul yang disebut pesan */
    public function denganHakTerkait(array $hakTerkait): self
    {
        $this->isi['hakTerkait'] = $hakTerkait;

        return $this;
    }

    /** Identitas tepercaya pengguna (peran dan SPPG) untuk prompt sistem. */
    public function denganIdentitas(string $peran, string $sppg): self
    {
        $this->isi['peran'] = $peran;
        $this->isi['sppg'] = $sppg;

        return $this;
    }

    /** @return list<string> */
    public function toolNames(): array
    {
        return $this->isi['toolNames'];
    }

    public function nonce(): string
    {
        return $this->isi['nonce'];
    }

    /** @return list<string> */
    public function otherModules(): array
    {
        return $this->isi['otherModules'];
    }

    public function foto(): bool
    {
        return $this->isi['foto'];
    }

    /** @return list<string> */
    public function hakTerkait(): array
    {
        return $this->isi['hakTerkait'];
    }

    public function peran(): string
    {
        return $this->isi['peran'];
    }

    public function sppg(): string
    {
        return $this->isi['sppg'];
    }
}
