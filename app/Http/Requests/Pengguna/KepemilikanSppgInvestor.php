<?php

namespace App\Http\Requests\Pengguna;

use App\Models\User;
use Illuminate\Validation\Validator;

/**
 * Otorisasi bersama tautkan/ganti kepemilikan SPPG investor (R-06a):
 * hanya Admin (UserPolicy::kelolaKepemilikan) dan target wajib berperan investor.
 */
trait KepemilikanSppgInvestor
{
    public function authorize(): bool
    {
        $target = $this->route('user');

        return $target instanceof User && $this->user()?->can('kelolaKepemilikan', $target) === true;
    }

    /** @return list<callable> */
    public function after(): array
    {
        return [function (Validator $validator): void {
            $target = $this->route('user');

            if ($target instanceof User && ! $target->isInvestor()) {
                $validator->errors()->add('user', 'Kepemilikan SPPG hanya untuk pengguna berperan investor.');
            }
        }];
    }
}
