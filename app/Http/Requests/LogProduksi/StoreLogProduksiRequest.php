<?php

namespace App\Http\Requests\LogProduksi;

use App\Http\Requests\Concerns\AturanStoreUpdate;
use App\Http\Requests\Concerns\HasAiDraftId;
use App\Http\Requests\Lampiran\AturanLampiranIds;
use App\Models\LogProduksi;
use Illuminate\Foundation\Http\FormRequest;
use Illuminate\Validation\Rule;

/**
 * Aturan log produksi (satu sumber; store, update, dan dry-run draf Agen AI). Foto lewat `lampiran_ids`
 * (POST /lampiran lebih dulu); `foto_path` dari body tidak diterima.
 */
class StoreLogProduksiRequest extends FormRequest
{
    use AturanStoreUpdate, HasAiDraftId;

    protected function log(): ?LogProduksi
    {
        $log = $this->route('log_produksi');

        return $log instanceof LogProduksi ? $log : null;
    }

    /** Policy dicek sebelum validasi agar peran tanpa hak mendapat 403 (bukan 422). */
    public function authorize(): bool
    {
        $log = $this->log();

        return $this->otorisasiStoreUpdate($log, LogProduksi::class);
    }

    /** @return array<string, mixed> */
    public function rules(): array
    {
        $log = $this->log();
        $wajib = $this->reqWajib($log === null);
        $sppgId = $log?->sppg_id ?? $this->user()->sppg_id;

        return ($log === null ? ['jadwal_produksi_id' => ['required', 'integer', Rule::exists('jadwal_produksis', 'id')->where('sppg_id', $sppgId)->whereNull('deleted_at')]] : []) + [
            'realisasi_porsi' => [$wajib, 'integer', 'min:0', 'max:1000000'],
            'porsi_food_sample' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'porsi_uji_organoleptik' => ['nullable', 'integer', 'min:0', 'max:1000000'],
            'sisa_makanan_kg' => ['sometimes', 'numeric', 'min:0', 'max:99999'],
            'waktu_mulai' => ['nullable', 'date_format:H:i'],
            'jam_selesai' => array_merge(['nullable', 'date_format:H:i'], $this->filled('waktu_mulai') ? ['after:waktu_mulai'] : []),
            'kendala' => ['nullable', 'string', 'max:2000'],
            ...$this->aiDraftRules(),
        ] + $this->aturanVersi($log === null) + AturanLampiranIds::untuk('log-produksi');
    }
}
