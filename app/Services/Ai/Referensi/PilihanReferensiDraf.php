<?php

namespace App\Services\Ai\Referensi;

use App\Enums\Role;
use App\Enums\StatusAiDraft;
use App\Models\AiDraft;
use App\Models\Scopes\SppgScope;
use App\Models\User;
use App\Services\Ai\ActingUser;
use App\Services\Ai\Catalog\DraftToolResolver;
use App\Services\Ai\Tools\WriteDraftTool;
use Illuminate\Support\Facades\DB;

/**
 * Pilihan rujukan tertunda pada AiDraft (payload `_pilihan`): rujukan nama yang AMBIGU disimpan sebagai daftar ID
 * kandidat (bukan nama), lalu dipilih pengguna lewat tombol Bot `ai_pilih` (atau langsung di formulir Mini App).
 *
 * Setiap pilihan dihitung ulang server: pengguna dimuat ulang (aktif), draf milik pengguna + SPPG sama + terbuka
 * (pending) + belum kedaluwarsa, dikunci lockForUpdate; tool pembuat masih tersedia untuk peran SAAT INI; token harus
 * untuk slot PERTAMA (kode() = indeks slot + posisi kandidat) dan kandidat masih milik SPPG pengguna
 * (ResolverReferensi::denganId, hak baca dicek).
 * Pilihan hanya MENGUBAH PAYLOAD DRAF; data modul tetap hanya tersimpan setelah konfirmasi (Simpan/Lanjutkan).
 *
 * Bentuk slot dan kode tombol ada di SlotPilihanDraf; penyajian slot untuk Bot/Mini App di
 * TampilanPilihanDraf.
 */
class PilihanReferensiDraf
{
    public const KUNCI = '_pilihan';

    /** Basis kode tombol (> ResolverReferensi::MAKS_PILIHAN): kode = indeks slot * KODE_BASIS + posisi kandidat. */
    public const KODE_BASIS = 8;

    private readonly DraftToolResolver $tools;

    private readonly TampilanPilihanDraf $tampilan;

    public function __construct(DraftToolResolver $tools, TampilanPilihanDraf $tampilan)
    {
        $this->tools = $tools;
        $this->tampilan = $tampilan;
    }

    /**
     * Slot pilihan tertunda yang berbentuk sah (urutan dipertahankan).
     *
     * @return list<array{jenis: string, kolom: string, indeks: int, dicari: string, jumlah: string, satuan: string, kandidat: list<int>, lebih_banyak: bool}>
     */
    public static function tertunda(AiDraft $draft): array
    {
        return SlotPilihanDraf::tertunda($draft);
    }

    /** Tool pembuat draf bila mendukung pilihan rujukan. */
    public function tool(AiDraft $draft): (WriteDraftTool&MemakaiPilihanReferensi)|null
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
        return $this->tampilan->berikut($user, $draft);
    }

    /**
     * Kontrak Mini App (GET /ai-drafts/{uuid} -> `pilihan_referensi`): slot tertunda + kandidat terkini milik SPPG
     * pengguna. `indeks` = posisi baris placeholder pada payload[kolom].
     *
     * @return list<array<string, mixed>>
     */
    public function untukTampilan(User $user, AiDraft $draft): array
    {
        return $this->tampilan->untukTampilan($user, $draft);
    }

    /**
     * Kode tombol `ai_pilih` untuk satu kandidat slot (lihat SlotPilihanDraf::kode).
     *
     * @param  array{indeks: int, kandidat: list<int>}  $slot
     */
    public static function kode(array $slot, int $kandidatId): ?int
    {
        return SlotPilihanDraf::kode($slot, $kandidatId);
    }

    /**
     * Terapkan pilihan pengguna (tombol Bot, $kode dari kode()) ke slot pertama draf. Kode untuk slot lain (layar
     * lama, slot sudah dipilih) atau posisi di luar daftar = TIDAK_BERLAKU. Tidak menulis data modul.
     */
    public function pilih(User $penekan, int $draftId, int $kode): HasilPilihan
    {
        $user = User::query()->withoutGlobalScopes()->find($penekan->getKey());

        if (! $user instanceof User || ! $user->canAuthenticate()) {
            return new HasilPilihan(HasilPilihan::DITOLAK);
        }

        return DB::transaction(function () use ($user, $draftId, $kode): HasilPilihan {
            $draft = $this->draftSiap($user, $draftId);

            if ($draft === null) {
                return new HasilPilihan(HasilPilihan::TIDAK_BERLAKU);
            }

            $siap = $this->siapkanPilihan($user, $draft, $kode);

            return $siap instanceof HasilPilihan ? $siap : $this->terapkanPilihan($user, $draft, $siap);
        });
    }

    /**
     * Tool, slot pertama, jenis, dan kandidat yang sah untuk kode tombol ini; HasilPilihan bila
     * kode tidak berlaku atau tool tidak lagi tersedia untuk peran pengguna.
     *
     * @return HasilPilihan|array{tool: WriteDraftTool&MemakaiPilihanReferensi, slot: array<string, mixed>, slots: list<array<string, mixed>>, jenis: JenisReferensi, kandidatId: int}
     */
    private function siapkanPilihan(User $user, AiDraft $draft, int $kode): HasilPilihan|array
    {
        $tool = $this->tool($draft);
        $slots = self::tertunda($draft);
        $slot = $slots[0] ?? null;
        $jenis = JenisReferensi::dari($slot['jenis'] ?? null);
        $kandidatId = SlotPilihanDraf::kandidatIdDari($slot, $kode);

        if ($tool === null || $jenis === null || ! is_int($kandidatId)) {
            return new HasilPilihan(HasilPilihan::TIDAK_BERLAKU, $draft);
        }

        if (! $tool->isAvailableFor($user)) {
            return new HasilPilihan(HasilPilihan::DITOLAK, $draft);
        }

        return ['tool' => $tool, 'slot' => $slot, 'slots' => $slots, 'jenis' => $jenis, 'kandidatId' => $kandidatId];
    }

    /**
     * Kandidat dimuat ulang ber-scope lalu diterapkan ke payload draf oleh tool pembuatnya.
     *
     * @param  array{tool: WriteDraftTool&MemakaiPilihanReferensi, slot: array<string, mixed>, slots: list<array<string, mixed>>, jenis: JenisReferensi, kandidatId: int}  $siap
     */
    private function terapkanPilihan(User $user, AiDraft $draft, array $siap): HasilPilihan
    {
        $tool = $siap['tool'];
        $hasil = ActingUser::run($user, fn () => $this->tampilan->kandidatTepat($user, $siap['jenis'], $siap['kandidatId']));

        if ($hasil->status === HasilResolusi::DITOLAK) {
            return new HasilPilihan(HasilPilihan::DITOLAK, $draft);
        }

        if (! $hasil->tepat()) {
            return new HasilPilihan(HasilPilihan::TIDAK_ADA, $draft, 'Pilihan itu sudah tidak tersedia. Pilih yang lain atau lengkapi di Mini App.');
        }

        $payload = ActingUser::run($user, fn () => $tool->terapkanPilihan($user, (array) $draft->payload, $siap['slot'], $hasil->item));

        if (is_string($payload)) {
            return new HasilPilihan(HasilPilihan::TIDAK_COCOK, $draft, $payload);
        }

        $this->simpanPilihan($user, $draft, ['tool' => $tool, 'slot' => $siap['slot'], 'slots' => $siap['slots'], 'payload' => $payload]);

        return new HasilPilihan(HasilPilihan::DIPILIH, $draft->refresh());
    }

    /** Draf terkunci yang milik pengguna, terbuka, dan belum kedaluwarsa; null bila tidak siap dipilih. */
    private function draftSiap(User $user, int $draftId): ?AiDraft
    {
        $query = AiDraft::query()->withoutGlobalScope(SppgScope::class);
        $query->whereKey($draftId);
        $draft = $query->lockForUpdate()->first();

        return $draft === null || ! $this->milik($user, $draft) || $draft->status !== StatusAiDraft::Pending || ! $draft->bisaDikonfirmasi()
            ? null
            : $draft;
    }

    /**
     * Simpan payload hasil pilihan: slot pertama dibuang, keyakinan diperbarui bila tak ada slot tersisa.
     *
     * @param  array{tool: WriteDraftTool, slot: array<string, mixed>, slots: list<array<string, mixed>>, payload: array<string, mixed>}  $konteks
     */
    private function simpanPilihan(User $user, AiDraft $draft, array $konteks): void
    {
        $tool = $konteks['tool'];
        $slot = $konteks['slot'];
        $slots = $konteks['slots'];
        $payload = $konteks['payload'];
        array_shift($slots);

        if ($slots === []) {
            unset($payload[self::KUNCI]);
        } else {
            $payload[self::KUNCI] = $slots;
        }

        $draft->forceFill(['payload' => $payload]);

        if ($slots === []) {
            $draft->forceFill(['confidence' => $this->keyakinanBaru($user, $draft, ['tool' => $tool, 'kolom' => $slot['kolom']])]);
        }

        $draft->save();
    }

    /**
     * Keyakinan kolom yang semua rujukannya kini terpilih: bawaan bila lolos Form Request, 0 bila masih bergalat.
     *
     * @param  array{tool: WriteDraftTool, kolom: string}  $konteks
     */
    private function keyakinanBaru(User $user, AiDraft $draft, array $konteks): array
    {
        $tool = $konteks['tool'];
        $kolom = $konteks['kolom'];

        $keyakinan = (array) ($draft->confidence ?? []);
        $cek = ActingUser::run($user, fn () => $tool->revalidate($user, $draft));
        $galat = $cek !== null && collect(array_keys($cek->errors))->contains(fn ($k) => explode('.', (string) $k)[0] === $kolom);
        $keyakinan[$kolom] = $galat ? 0.0 : round((float) config('ai.drafts.default_confidence', 0.8), 2);

        return $keyakinan;
    }

    /** Pemilik + SPPG draf = SPPG pengguna SAAT INI (sama dengan AiDraftExecutor). Admin tidak memakai pilihan rujukan. */
    private function milik(User $user, AiDraft $draft): bool
    {
        ['user_id' => $pemilikId, 'sppg_id' => $sppgDraft] = $draft->only(['user_id', 'sppg_id']);
        $sppgUser = $user->sppg_id;
        $role = $user->role;

        return (int) $pemilikId === (int) $user->getKey()
            && $role !== Role::Admin && $role !== Role::Investor
            && $sppgUser !== null && $sppgDraft !== null
            && (int) $sppgDraft === (int) $sppgUser;
    }
}
