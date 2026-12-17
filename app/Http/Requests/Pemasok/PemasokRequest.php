<?php

namespace App\Http\Requests\Pemasok;

use App\Enums\JenisPemasok;
use App\Http\Requests\Concerns\AturanStoreUpdate;
use App\Http\Requests\Concerns\HasAiDraftId;
use App\Http\Requests\Concerns\ResolvesTargetSppg;
use App\Rules\NomorTelepon;
use Illuminate\Foundation\Http\FormRequest;

abstract class PemasokRequest extends FormRequest
{
    use AturanStoreUpdate, HasAiDraftId, ResolvesTargetSppg;

    abstract protected function creating(): bool;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $req = $this->reqWajib($this->creating());

        $rules = [
            'nama' => $this->teksWajib($req),
            'jenis' => $this->enumWajib($req, JenisPemasok::class),
            'kontak' => ['nullable', new NomorTelepon],
            'alamat' => $this->teksOpsional(),
            'jenis_bahan' => $this->teksOpsional(),
            'is_active' => $this->booleanOpsional(),
        ];

        return $this->aturanDenganSppg($rules, $this->creating()) + $this->aiDraftRules();
    }
}
