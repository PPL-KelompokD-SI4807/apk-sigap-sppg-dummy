<?php

namespace App\Services\Ai\Referensi;

use App\Models\AiDraft;

/**
 * Bentuk slot pilihan rujukan tertunda pada payload AiDraft (kunci `_pilihan`) dan kode tombol
 * pemilihnya: pembacaan slot yang sah dan penerjemahan kode tombol menjadi kandidat.
 */
final class SlotPilihanDraf
{
    /**
     * Slot pilihan tertunda yang berbentuk sah (urutan dipertahankan).
     *
     * @return list<array{jenis: string, kolom: string, indeks: int, dicari: string, jumlah: string, satuan: string, kandidat: list<int>, lebih_banyak: bool}>
     */
    public static function tertunda(AiDraft $draft): array
    {
        $slots = ((array) $draft->payload)[PilihanReferensiDraf::KUNCI] ?? null;

        if (! is_array($slots)) {
            return [];
        }

        $sah = [];

        foreach ($slots as $slot) {
            $slotSah = self::slotSah($slot);

            if ($slotSah !== null) {
                $sah[] = $slotSah;
            }
        }

        return $sah;
    }

    /** @return array{jenis: string, kolom: string, indeks: int, dicari: string, jumlah: string, satuan: string, kandidat: list<int>, lebih_banyak: bool}|null */
    private static function slotSah(mixed $slot): ?array
    {
        if (! self::bentukSah($slot)) {
            return null;
        }

        ['jenis' => $jenis, 'kolom' => $kolom, 'indeks' => $indeks, 'kandidat' => $kandidat] = $slot;

        return [
            'jenis' => $jenis,
            'kolom' => $kolom,
            'indeks' => $indeks,
            'dicari' => self::teksSlot($slot, 'dicari'),
            'jumlah' => self::teksSlot($slot, 'jumlah'),
            'satuan' => self::teksSlot($slot, 'satuan'),
            'kandidat' => array_values(array_filter($kandidat, fn ($id) => is_int($id) && $id > 0)),
            'lebih_banyak' => (bool) ($slot['lebih_banyak'] ?? false),
        ];
    }

    /** Slot mentah dari payload wajib memuat jenis, kolom, indeks, dan daftar kandidat. */
    private static function bentukSah(mixed $slot): bool
    {
        if (! is_array($slot)) {
            return false;
        }

        $slot += ['jenis' => null, 'kolom' => null, 'indeks' => null, 'kandidat' => null];
        ['jenis' => $jenis, 'kolom' => $kolom, 'indeks' => $indeks, 'kandidat' => $kandidat] = $slot;

        return is_string($jenis) && is_string($kolom) && is_int($indeks) && is_array($kandidat);
    }

    /** @param  array<string, mixed>  $slot */
    private static function teksSlot(array $slot, string $kunci): string
    {
        return is_string($slot[$kunci] ?? null) ? $slot[$kunci] : '';
    }

    /**
     * Kode tombol `ai_pilih` (bot_aksi.subjek_versi) = indeks slot dikali basis ditambah posisi
     * kandidat pada daftar slot. Token terikat ke slot (indeks baris placeholder) dan posisi
     * kandidat; ID kandidat diambil ulang dari draf saat ditekan. Null bila kandidat bukan
     * bagian slot.
     *
     * @param  array{indeks: int, kandidat: list<int>}  $slot
     */
    public static function kode(array $slot, int $kandidatId): ?int
    {
        ['indeks' => $indeks, 'kandidat' => $kandidat] = $slot;
        $posisi = array_search($kandidatId, $kandidat, true);

        return $posisi === false || $posisi >= PilihanReferensiDraf::KODE_BASIS || $indeks < 0
            ? null
            : $indeks * PilihanReferensiDraf::KODE_BASIS + $posisi;
    }

    /** ID kandidat dari kode tombol untuk slot pertama; null bila kode bukan untuk slot itu. */
    public static function kandidatIdDari(?array $slot, int $kode): ?int
    {
        if ($kode < 0 || $slot === null) {
            return null;
        }

        ['indeks' => $indeks, 'kandidat' => $kandidat] = $slot;

        if (intdiv($kode, PilihanReferensiDraf::KODE_BASIS) !== $indeks) {
            return null;
        }

        $kandidatId = $kandidat[$kode % PilihanReferensiDraf::KODE_BASIS] ?? null;

        return is_int($kandidatId) ? $kandidatId : null;
    }
}
