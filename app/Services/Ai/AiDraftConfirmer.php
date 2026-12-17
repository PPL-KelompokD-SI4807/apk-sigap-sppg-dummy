<?php

namespace App\Services\Ai;

use App\Enums\StatusAiDraft;
use App\Models\AiDraft;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/**
 * Menandai AiDraft "confirmed" setelah aksi tulis (store/update) dari draf berhasil.
 *
 * Dipanggil controller modul DI DALAM transaksi aksi tulisnya, sehingga bila draf tidak sah
 * (milik pengguna lain, modul berbeda, sudah dipakai, atau kedaluwarsa) seluruh aksi dibatalkan
 * dengan 422 pada field `ai_draft_id`.
 */
class AiDraftConfirmer
{
    /**
     * Konfirmasi draf sesuai konteks endpoint (lihat KonfirmasiDraf): aksi draf harus cocok
     * dengan aksi endpoint dan penanda sub-modulnya.
     */
    public function confirm(KonfirmasiDraf $konteks): ?AiDraft
    {
        $uuid = $konteks->uuid;

        if ($uuid === null || $uuid === '') {
            return null;
        }

        // Investor baca saja (R-06a): tidak pernah mengonfirmasi draf (lapis kedua selain Policy modul).
        if ($konteks->user->isInvestor()) {
            throw ValidationException::withMessages([
                'ai_draft_id' => ['Draf AI tidak ditemukan, sudah dipakai, atau kedaluwarsa.'],
            ]);
        }

        $query = AiDraft::query();
        $query->where('uuid', $uuid);
        $draft = $query->lockForUpdate()->first();

        if ($draft === null || ! $konteks->cocok($draft)) {
            throw ValidationException::withMessages([
                'ai_draft_id' => ['Draf AI tidak ditemukan, sudah dipakai, atau kedaluwarsa.'],
            ]);
        }

        $draft->forceFill(['status' => StatusAiDraft::Confirmed, 'confirmed_at' => now()])->save();

        return $draft;
    }

    /**
     * Query string opsional `ai_draft_id` pada DELETE (body DELETE tidak andal lewat proxy/fetch).
     * Tanpa parameter = null (perilaku lama); bukan uuid = 422 pada `ai_draft_id`.
     */
    public function uuidDariQuery(Request $request): ?string
    {
        $nilai = $request->query('ai_draft_id');

        if ($nilai === null) {
            return null;
        }

        $validator = Validator::make(['ai_draft_id' => $nilai], ['ai_draft_id' => ['string', 'uuid']]);

        if ($validator->fails()) {
            throw new ValidationException($validator);
        }

        return (string) $nilai;
    }

    /**
     * Konfirmasi draf HAPUS (aksi Delete, target record pada konteks) dari query `ai_draft_id`.
     * Pengguna dan uuid draf diambil dari request; konteks hanya membawa modul, target, dan
     * penanda sub-modul endpoint. Panggil DI DALAM transaksi hapus, setelah guard bisnis lolos.
     */
    public function confirmDelete(Request $request, KonfirmasiDraf $konteks): ?AiDraft
    {
        return $this->confirm($konteks->untukHapus($this->uuidDariQuery($request), $request->user()));
    }
}
