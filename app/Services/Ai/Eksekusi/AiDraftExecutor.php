<?php

namespace App\Services\Ai\Eksekusi;

use App\Enums\StatusAiDraft;
use App\Models\AiDraft;
use App\Models\User;
use App\Services\Ai\Catalog\DraftToolResolver;
use App\Services\Ai\Drafts\GalatDraf;
use App\Services\Ai\Eksekusi\Concerns\MembatalkanDraf;
use App\Services\Ai\Eksekusi\Concerns\MenjalankanDraf;
use App\Services\Ai\Referensi\PilihanReferensiDraf;
use App\Services\Ai\Tools\WriteDraftTool;
use App\Services\Auth\SesiService;

/**
 * Menjalankan AiDraft setelah KONFIRMASI MANUSIA lewat tombol Bot (Lanjutkan / "Ya, yakin"). Generik untuk semua
 * peran dan modul: hak SELALU dihitung ulang dari pengguna penekan tombol (bukan dari isi draf atau callback):
 *
 *   1. pengguna dimuat ulang dari basis data; aktif + punya sesi login penuh (tanpa sesi: TANPA_SESI, draf tetap);
 *   2. draf milik pengguna itu, status terbuka sesuai langkah, belum kedaluwarsa (TTL ai.drafts.ttl_minutes);
 *   3. tool pembuat draf (ai_drafts.tool) masih tersedia untuk peran SAAT INI (Rbac + unit relawan + Policy);
 *   4. draf dapat dijalankan dari chat (rute REST, tanpa berkas, tanpa isian berkeyakinan rendah);
 *   5. aksi berbahaya: DUA LANGKAH (pending -> menunggu_konfirmasi_ulang -> dijalankan); lompat langkah ditolak;
 *   6. di dalam transaksi + lockForUpdate baris draf (klik ganda/balapan dengan Mini App diserialkan): status dicek
 *      ulang, sidik target dibandingkan (data berubah -> BERUBAH), Form Request dijalankan ulang (dry-run), lalu SATU
 *      sub-request REST (PermintaanInternal) dengan payload TERSIMPAN yang disaring ke kunci aturan Form Request;
 *      stack REST menjalankan Policy + Form Request + Service lagi. Non-2xx -> rollback, draf `gagal` (kecuali 429).
 *   7. audit `ai_eksekusi_draf` bersumber `ai` (tool, aksi, kode hasil, status HTTP, id hasil) tanpa token/rahasia;
 *      perubahan model di dalam sub-request juga tercatat bersumber `ai` (AuditLog::withSource).
 * Rahasia hasil (token undangan) hanya dikembalikan di HasilEksekusi::$rahasia (memori) untuk pesan langsung.
 *
 * Langkah menjalankan ada di Concerns\MenjalankanDraf, pembatalan di Concerns\MembatalkanDraf,
 * dan penulisan audit di AuditEksekusiDraf.
 */
class AiDraftExecutor
{
    use MembatalkanDraf;
    use MenjalankanDraf;

    public const LANJUT = 'lanjut';

    public const YAKIN = 'yakin';

    private readonly DraftToolResolver $resolver;

    private readonly SesiService $sesi;

    private readonly PermintaanInternal $permintaan;

    public function __construct(DraftToolResolver $resolver, SesiService $sesi, PermintaanInternal $permintaan)
    {
        $this->resolver = $resolver;
        $this->sesi = $sesi;
        $this->permintaan = $permintaan;
    }

    /** Tool pembuat draf bila draf ini memakai layar konfirmasi chat (tool punya eksekusi()), selain itu null. */
    public function toolUntuk(AiDraft $draft): ?WriteDraftTool
    {
        $tool = $this->resolver->resolve($draft);

        return $tool?->eksekusi() === null ? null : $tool;
    }

    /** @return list<string> kolom berkeyakinan rendah (mis. salah dengar suara) */
    public function perluDicek(AiDraft $draft): array
    {
        $ambang = (float) config('ai.drafts.low_confidence', 0.7);

        return array_values(array_map('strval', array_keys(array_filter((array) ($draft->confidence ?? []), fn ($c) => is_numeric($c) && (float) $c < $ambang))));
    }

    /**
     * Hambatan menjalankan draf dari chat TANPA efek (null = boleh): TIDAK_BERLAKU, DITOLAK, HANYA_MINIAPP.
     * Dipakai layar konfirmasi (tombol Lanjutkan hanya tampil bila null) dan setiap klik.
     */
    public function hambatan(User $user, AiDraft $draft, ?WriteDraftTool $tool): ?string
    {
        if ((int) $draft->user_id !== (int) $user->getKey() || ! $this->sppgCocok($user, $draft) || ! $draft->bisaDikonfirmasi() || $tool === null) {
            return HasilEksekusi::TIDAK_BERLAKU;
        }

        if (! $user->canAuthenticate() || ! $tool->isAvailableFor($user)) {
            return HasilEksekusi::DITOLAK;
        }

        return $this->hambatanMiniApp($draft, $tool) ? HasilEksekusi::HANYA_MINIAPP : null;
    }

    /**
     * Draf hanya dapat diselesaikan di Mini App: tool tidak dapat dijalankan dari chat, ada
     * isian berkeyakinan rendah, rujukan nama masih ambigu (payload `_pilihan`, harus dipilih
     * pengguna lebih dulu), atau draf "perlu diperbaiki" (payload `_galat`).
     */
    private function hambatanMiniApp(AiDraft $draft, WriteDraftTool $tool): bool
    {
        return ! ($tool->eksekusi()?->dapatDijalankan() ?? false)
            || $this->perluDicek($draft) !== []
            || PilihanReferensiDraf::tertunda($draft) !== []
            || GalatDraf::ada($draft);
    }

    /**
     * SPPG draf harus sama dengan SPPG pengguna SAAT INI (aturan sama dengan DraftService::ownQuery): Admin = draf tanpa
     * SPPG; peran lain = users.sppg_id sekarang. Pengguna yang dipindah SPPG setelah draf dibuat tidak dapat menjalankannya.
     */
    private function sppgCocok(User $user, AiDraft $draft): bool
    {
        $sppgDraft = $draft->sppg_id;

        if ($user->isAdmin()) {
            return $sppgDraft === null;
        }

        $sppgUser = $user->sppg_id;

        return $sppgUser !== null && ! $user->isInvestor() && $sppgDraft !== null && (int) $sppgDraft === (int) $sppgUser;
    }

    /**
     * Satu langkah konfirmasi dari tombol Bot. $langkah = LANJUT (tombol Lanjutkan) atau YAKIN ("Ya, yakin").
     */
    public function langkah(User $penekan, int $draftId, string $langkah): HasilEksekusi
    {
        $user = User::query()->withoutGlobalScopes()->find($penekan->getKey());

        if (! $user instanceof User || ! $user->canAuthenticate()) {
            return new HasilEksekusi(HasilEksekusi::DITOLAK);
        }

        if (! $this->sesi->punyaSesiPenuh($user)) {
            return new HasilEksekusi(HasilEksekusi::TANPA_SESI);
        }

        $draft = AiDraft::query()->withoutGlobalScopes()->find($draftId);

        if ($draft === null || (int) $draft->user_id !== (int) $user->getKey()) {
            return new HasilEksekusi(HasilEksekusi::TIDAK_BERLAKU);
        }

        $tool = $this->toolUntuk($draft);
        $hambatan = $this->hambatan($user, $draft, $tool);

        if ($hambatan !== null) {
            return $this->tolakSebelumJalan($user, $draft, $hambatan);
        }

        /** @var WriteDraftTool $tool */
        $berbahaya = $tool->berbahaya($draft);

        if ($langkah === self::LANJUT && $berbahaya) {
            return $this->klaimKonfirmasiUlang($user, $draft);
        }

        // "Ya, yakin" hanya untuk aksi berbahaya yang SUDAH melewati langkah 1; Lanjutkan hanya untuk aksi biasa.
        if ($langkah === self::YAKIN && ! $berbahaya) {
            return new HasilEksekusi(HasilEksekusi::TIDAK_BERLAKU);
        }

        return $this->jalankan($user, (int) $draft->getKey(), $berbahaya ? StatusAiDraft::MenungguKonfirmasiUlang : StatusAiDraft::Pending);
    }

    /** Penolakan sebelum langkah apa pun dijalankan (hak dicabut, draf tidak berlaku, hanya Mini App). */
    private function tolakSebelumJalan(User $user, AiDraft $draft, string $kode): HasilEksekusi
    {
        if ($kode === HasilEksekusi::DITOLAK) {
            return $this->tutupGagal($user, (int) $draft->getKey(), new EksekusiDitolak($kode));
        }

        if ($kode === HasilEksekusi::TIDAK_BERLAKU && $draft->status->terbuka() && $draft->isKedaluwarsa()) {
            AiDraft::query()->withoutGlobalScopes()->whereKey($draft->getKey())->whereIn('status', StatusAiDraft::nilaiTerbuka())
                ->update(['status' => StatusAiDraft::Expired->value, 'updated_at' => now()]);
        }

        return new HasilEksekusi($kode, null, $draft);
    }

    /**
     * Draf yang ditolak/gagal ditutup (`gagal`) agar tidak dapat dicoba ulang dari tombol lama; kecuali "terlalu cepat"
     * (429) dan draf yang memang tidak berlaku lagi. Audit tetap ditulis.
     */
    private function tutupGagal(User $user, int $draftId, EksekusiDitolak $e): HasilEksekusi
    {
        $draft = AiDraft::query()->withoutGlobalScopes()->find($draftId);
        $kode = $e->kode;
        $http = $e->http;

        if ($draft !== null && (int) $draft->user_id === (int) $user->getKey()
            && ! in_array($kode, [HasilEksekusi::TERLALU_CEPAT, HasilEksekusi::TIDAK_BERLAKU, HasilEksekusi::HANYA_MINIAPP], true)) {
            AiDraft::query()->withoutGlobalScopes()->whereKey($draftId)->whereIn('status', StatusAiDraft::nilaiTerbuka())->update([
                'status' => StatusAiDraft::Gagal->value,
                'hasil' => json_encode(array_filter(['kode' => $kode, 'http' => $http, 'lewat' => 'bot'], fn ($v) => $v !== null)),
                'updated_at' => now(),
            ]);
            $draft->refresh();
            AuditEksekusiDraf::catat($user, $draft, ['kode' => $kode, 'http' => $http]);
        }

        return new HasilEksekusi($kode, $e->pesan, $draft);
    }
}
