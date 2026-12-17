<?php

namespace App\Services\Ai\Referensi;

use App\Models\AiDraft;
use App\Models\User;
use App\Services\Ai\ActingUser;
use App\Services\Ai\Catalog\DraftToolResolver;
use App\Services\Ai\Tools\WriteDraftTool;

/**
 * Penyajian pilihan rujukan tertunda untuk ditampilkan: slot berikut pada tombol Bot dan
 * kontrak Mini App. Kandidat selalu dimuat ulang ber-scope SPPG pengguna saat ini.
 */
final class TampilanPilihanDraf
{
    private readonly DraftToolResolver $tools;

    private readonly ResolverReferensi $resolver;

    public function __construct(DraftToolResolver $tools, ResolverReferensi $resolver)
    {
        $this->tools = $tools;
        $this->resolver = $resolver;
    }

    /** Kandidat terpilih dimuat ulang ber-scope SPPG pengguna (hak baca dicek resolver). */
    public function kandidatTepat(User $user, JenisReferensi $jenis, int $kandidatId): HasilResolusi
    {
        return $this->resolver->denganId($user, $jenis, $kandidatId);
    }

    /** Tool pembuat draf bila mendukung pilihan rujukan. */
    private function tool(AiDraft $draft): (WriteDraftTool&MemakaiPilihanReferensi)|null
    {
        $tool = $this->tools->resolve($draft);

        return $tool instanceof MemakaiPilihanReferensi ? $tool : null;
    }

    /**
     * Slot berikut untuk ditampilkan (kandidat dimuat ulang ber-scope; yang sudah tidak ada dilewati).
     *
     * @return array{slot: array<string, mixed>, jenis: JenisReferensi, kandidat: list<KandidatReferensi>, keterangan: string}|null
     */
    public function berikut(User $user, AiDraft $draft): ?array
    {
        $slot = SlotPilihanDraf::tertunda($draft)[0] ?? null;
        $tool = $this->tool($draft);

        if ($slot === null || $tool === null) {
            return null;
        }

        ['jenis' => $kunciJenis, 'kandidat' => $kandidatId] = $slot;
        $jenis = JenisReferensi::dari($kunciJenis);

        if ($jenis === null) {
            return null;
        }

        $kandidat = ActingUser::run($user, fn () => array_values($this->resolver->banyakId($user, $jenis, $kandidatId)));

        return ['slot' => $slot, 'jenis' => $jenis, 'kandidat' => $kandidat, 'keterangan' => $tool->keteranganSlot($slot)];
    }

    /**
     * Kontrak Mini App (GET /ai-drafts/{uuid} -> `pilihan_referensi`): slot tertunda + kandidat
     * terkini milik SPPG pengguna. `indeks` = posisi baris placeholder pada payload[kolom].
     *
     * @return list<array<string, mixed>>
     */
    public function untukTampilan(User $user, AiDraft $draft): array
    {
        if ($this->tool($draft) === null) {
            return [];
        }

        $hasil = [];

        foreach (SlotPilihanDraf::tertunda($draft) as $slot) {
            ['jenis' => $kunciJenis] = $slot;
            $jenis = JenisReferensi::dari($kunciJenis);

            if ($jenis !== null) {
                $hasil[] = $this->itemTampilan($user, $slot, $jenis);
            }
        }

        return $hasil;
    }

    /**
     * Satu slot untuk kontrak Mini App beserta kandidat terkininya.
     *
     * @param  array<string, mixed>  $slot
     * @return array<string, mixed>
     */
    private function itemTampilan(User $user, array $slot, JenisReferensi $jenis): array
    {
        ['kolom' => $kolom, 'indeks' => $indeks, 'dicari' => $dicari, 'jumlah' => $jumlah, 'satuan' => $satuan,
            'kandidat' => $kandidatId, 'lebih_banyak' => $lebihBanyak] = $slot;
        $kandidat = ActingUser::run($user, fn () => array_values($this->resolver->banyakId($user, $jenis, $kandidatId)));

        return [
            'kolom' => $kolom,
            'indeks' => $indeks,
            'jenis' => $jenis->kunci,
            'dicari' => $dicari,
            'jumlah' => $jumlah,
            'satuan' => $satuan,
            'kandidat' => array_map(fn (KandidatReferensi $k) => $k->toArray(), $kandidat),
            'lebih_banyak' => $lebihBanyak,
        ];
    }
}
