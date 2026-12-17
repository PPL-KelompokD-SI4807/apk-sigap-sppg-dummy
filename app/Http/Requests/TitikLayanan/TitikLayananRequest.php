<?php

namespace App\Http\Requests\TitikLayanan;

use App\Enums\JenisTitikLayanan;
use App\Http\Requests\Concerns\AturanStoreUpdate;
use App\Http\Requests\Concerns\HasAiDraftId;
use App\Http\Requests\Concerns\ResolvesTargetSppg;
use App\Rules\NomorTelepon;
use Illuminate\Foundation\Http\FormRequest;

/**
 * Aturan validasi titik layanan. `pic_telegram_chat_id` tidak dapat diisi dari body
 * (hanya lewat undangan PIC); `sppg_id` hanya saat membuat (Admin).
 */
abstract class TitikLayananRequest extends FormRequest
{
    use AturanStoreUpdate, HasAiDraftId, ResolvesTargetSppg;

    abstract protected function creating(): bool;

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $req = $this->reqWajib($this->creating());

        $rules = [
            'nama' => $this->teksWajib($req),
            'jenis' => $this->enumWajib($req, JenisTitikLayanan::class),
            'alamat' => $this->teksWajib($req),
            'jarak_km' => ['sometimes', 'numeric', 'min:0', 'max:9999.99'],
            'jumlah_sasaran' => ['sometimes', 'integer', 'min:0', 'max:100000'],
            'pic_nama' => $this->teksWajib($req),
            'pic_telepon' => ['nullable', new NomorTelepon],
            'is_active' => $this->booleanOpsional(),
        ];

        return $this->aturanDenganSppg($rules, $this->creating()) + $this->aiDraftRules();
    }
}
