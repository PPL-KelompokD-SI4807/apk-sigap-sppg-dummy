<?php

namespace App\Http\Requests\Concerns;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Validation\Rule;

/**
 * Pola bersama Form Request store/update satu sumber (juga dipakai dry-run
 * draf Agen AI): kewajiban field mengikuti mode buat/ubah, kunci optimistik
 * `versi` hanya pada ubah, dan otorisasi Policy create-vs-update.
 */
trait AturanStoreUpdate
{
    /** 'required' saat membuat, 'sometimes' saat mengubah. */
    protected function reqWajib(bool $membuat): string
    {
        return $membuat ? 'required' : 'sometimes';
    }

    /** Teks wajib/sometimes dengan batas panjang. @return list<string> */
    protected function teksWajib(string $req, int $maks = 255): array
    {
        return [$req, 'string', 'max:'.$maks];
    }

    /** Teks opsional (nullable) dengan batas panjang. @return list<string> */
    protected function teksOpsional(int $maks = 255): array
    {
        return ['nullable', 'string', 'max:'.$maks];
    }

    /** Enum wajib/sometimes. @return list<mixed> */
    protected function enumWajib(string $req, string $kelasEnum): array
    {
        return [$req, Rule::enum($kelasEnum)];
    }

    /** Enum opsional (nullable). @return list<mixed> */
    protected function enumOpsional(string $kelasEnum): array
    {
        return ['nullable', Rule::enum($kelasEnum)];
    }

    /** Boolean opsional (sometimes). @return list<string> */
    protected function booleanOpsional(): array
    {
        return ['sometimes', 'boolean'];
    }

    /**
     * Aturan `versi` kunci optimistik: hanya diterima pada ubah.
     *
     * @return array<string, list<string>>
     */
    protected function aturanVersi(bool $membuat): array
    {
        return $membuat ? [] : ['versi' => ['sometimes', 'integer', 'min:1']];
    }

    /**
     * Policy dicek sebelum validasi agar peran tanpa hak mendapat 403 (bukan 422):
     * model rute ada = update, tidak ada = create.
     */
    protected function otorisasiStoreUpdate(?Model $model, string $kelasModel): bool
    {
        return $model !== null
            ? $this->user()->can('update', $model)
            : $this->user()->can('create', $kelasModel);
    }
}
