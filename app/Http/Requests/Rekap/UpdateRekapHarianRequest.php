<?php

namespace App\Http\Requests\Rekap;

use App\Http\Requests\Concerns\HasAiDraftId;
use Illuminate\Foundation\Http\FormRequest;

class UpdateRekapHarianRequest extends FormRequest
{
    use HasAiDraftId;

    public function authorize(): bool
    {
        return $this->user()?->can('update', $this->route('rekapHarian')) ?? false;
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        return [
            'catatan' => ['present', 'nullable', 'string', 'max:1000'],
            ...$this->aiDraftRules(),
        ];
    }
}
