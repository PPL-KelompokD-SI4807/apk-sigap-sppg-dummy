<?php

namespace App\Http\Requests\Pengguna;

use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * POST /pengguna/{user}/kepemilikan-sppg (R-06a): tautkan satu SPPG ke investor (idempoten).
 * Hanya Admin (UserPolicy::kelolaKepemilikan); target wajib berperan investor.
 */
class TautkanKepemilikanSppgRequest extends FormRequest
{
    use KepemilikanSppgInvestor;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'sppg_id' => ['required', 'integer', Rule::exists('sppgs', 'id')->whereNull('deleted_at')],
        ];
    }

    /** @return array<string, string> */
    public function messages(): array
    {
        return ['sppg_id.exists' => 'SPPG tidak ditemukan.'];
    }
}
