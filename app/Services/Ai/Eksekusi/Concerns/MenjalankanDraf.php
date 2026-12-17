<?php

namespace App\Services\Ai\Eksekusi\Concerns;

use App\Enums\StatusAiDraft;
use App\Models\AiDraft;
use App\Models\AuditLog;
use App\Models\User;
use App\Services\Ai\ActingUser;
use App\Services\Ai\Eksekusi\AuditEksekusiDraf;
use App\Services\Ai\Eksekusi\EksekusiDitolak;
use App\Services\Ai\Eksekusi\HasilEksekusi;
use App\Services\Ai\Eksekusi\ResponsInternal;
use App\Services\Ai\Tools\WriteDraftTool;
use Illuminate\Support\Facades\DB;
use Throwable;

/**
 * Langkah menjalankan AiDraft yang sudah terkonfirmasi (bagian AiDraftExecutor): klaim langkah
 * pertama aksi berbahaya, transaksi + kunci baris draf, pemeriksaan ulang keadaan target dan
 * Form Request, lalu satu sub-request REST dengan payload tersimpan.
 */
trait MenjalankanDraf
{
    /** Klaim langkah pertama aksi berbahaya (pending menjadi menunggu konfirmasi ulang). */
    private function klaimKonfirmasiUlang(User $user, AiDraft $draft): HasilEksekusi
    {
        $query = AiDraft::query()->withoutGlobalScopes();
        $query->whereKey($draft->getKey());
        $query->where('user_id', $user->getKey());
        $query->where('status', StatusAiDraft::Pending->value);
        $query->where('expires_at', '>', now());
        $diklaim = $query->update(['status' => StatusAiDraft::MenungguKonfirmasiUlang->value, 'konfirmasi_pertama_at' => now(), 'updated_at' => now()]) === 1;

        return $diklaim
            ? new HasilEksekusi(HasilEksekusi::KONFIRMASI_ULANG, draft: $draft->refresh())
            : new HasilEksekusi(HasilEksekusi::TIDAK_BERLAKU);
    }

    private function jalankan(User $user, int $draftId, StatusAiDraft $statusDiharapkan): HasilEksekusi
    {
        $sesi = $this->sesi->tokenSesiPenuh($user);

        if ($sesi === null) {
            return new HasilEksekusi(HasilEksekusi::TANPA_SESI);
        }

        try {
            [$draft, $rahasia] = DB::transaction(function () use ($user, $draftId, $statusDiharapkan, $sesi): array {
                [$draft, $tool, $cek] = $this->siapkanEksekusi($user, $draftId, $statusDiharapkan);
                $respons = $this->kirimSubRequest($user, $draft, ['tool' => $tool, 'cek' => $cek, 'sesi' => $sesi]);

                [$simpan, $rahasia] = $tool->olahHasil($respons->json ?? [], $draft);
                $this->simpanSukses($user, $draft, $respons->status, $simpan);

                return [$draft, $rahasia];
            });
        } catch (EksekusiDitolak $e) {
            return $this->tutupGagal($user, $draftId, $e);
        } catch (Throwable $e) {
            report($e);

            return $this->tutupGagal($user, $draftId, new EksekusiDitolak(HasilEksekusi::GAGAL));
        }

        return new HasilEksekusi(HasilEksekusi::SUKSES, null, $draft, $rahasia);
    }

    /** @return array{0: AiDraft, 1: WriteDraftTool, 2: mixed} */
    private function siapkanEksekusi(User $user, int $draftId, StatusAiDraft $statusDiharapkan): array
    {
        $query = AiDraft::query()->withoutGlobalScopes();
        $query->whereKey($draftId);
        $draft = $query->lockForUpdate()->first();

        if ($draft === null || ! $this->draftSiapEksekusi($user, $draft, $statusDiharapkan)) {
            throw new EksekusiDitolak(HasilEksekusi::TIDAK_BERLAKU);
        }

        $tool = $this->toolUntuk($draft);
        $hambatan = $this->hambatan($user, $draft, $tool);

        if ($hambatan !== null || $tool === null) {
            throw new EksekusiDitolak($hambatan ?? HasilEksekusi::TIDAK_BERLAKU);
        }

        // Keadaan target + Form Request dihitung ulang atas nama pengguna penekan (SppgScope + Policy).
        [$sidik, $cek] = ActingUser::run($user, fn () => [$tool->sidikTargetSaatIni($user, $draft), $tool->revalidate($user, $draft)]);
        $this->periksaSidik($draft, $sidik, $cek);

        return [$draft, $tool, $cek];
    }

    /** @param array{tool: WriteDraftTool, cek: mixed, sesi: mixed} $konteks */
    private function kirimSubRequest(User $user, AiDraft $draft, array $konteks): ResponsInternal
    {
        $tool = $konteks['tool'];
        $spec = $tool->eksekusi();
        $body = $tool->bodyEksekusi($draft, $konteks['cek']);
        $header = [];
        $uuid = $draft->uuid;
        $metode = $spec->metode;
        $parameterRute = $spec->parameterRute;

        if ($spec->kirimAiDraftId) {
            $body['ai_draft_id'] = $uuid;

            if ($metode === 'POST') {
                $header['Idempotency-Key'] = $uuid;
            }
        }

        $uri = route((string) $spec->rute, $parameterRute === null ? [] : [$parameterRute => (int) $draft->target_id], false);
        $respons = AuditLog::withSource('ai', fn () => $this->permintaan->kirim($user, $konteks['sesi'], ['metode' => $metode, 'uri' => $uri, 'body' => $body, 'header' => $header]));

        if (! $respons->sukses()) {
            throw $respons->sebagaiPenolakan();
        }

        return $respons;
    }

    /** Draf terkunci milik pengguna penekan, berstatus diharapkan, dan belum kedaluwarsa. */
    private function draftSiapEksekusi(User $user, AiDraft $draft, StatusAiDraft $statusDiharapkan): bool
    {
        ['user_id' => $pemilikId, 'status' => $status] = $draft->only(['user_id', 'status']);

        return (int) $pemilikId === (int) $user->getKey()
            && $status === $statusDiharapkan
            && ! $draft->isKedaluwarsa();
    }

    /** Sidik target dan hasil validasi ulang harus cocok dengan keadaan saat draf dibuat. */
    private function periksaSidik(AiDraft $draft, mixed $sidik, mixed $cek): void
    {
        $sidikTersimpan = $draft->sidik_target;

        if ($sidik === false) {
            throw new EksekusiDitolak(HasilEksekusi::TIDAK_ADA);
        }

        if ($sidikTersimpan !== null && $sidik !== $sidikTersimpan) {
            throw new EksekusiDitolak(HasilEksekusi::BERUBAH);
        }

        if ($cek !== null && ! $cek->authorized) {
            throw new EksekusiDitolak(HasilEksekusi::DITOLAK);
        }
    }

    /**
     * Simpan hasil eksekusi sukses dan catat auditnya. Hanya kode + id/status yang disimpan:
     * TIDAK PERNAH token/tautan/rahasia.
     *
     * @param  array<string, int|string|bool|null>  $simpan
     */
    private function simpanSukses(User $user, AiDraft $draft, int $http, array $simpan): void
    {
        $draft->refresh();
        $draft->forceFill([
            'status' => StatusAiDraft::Confirmed,
            'confirmed_at' => $draft->confirmed_at ?? now(),
            'hasil' => ['kode' => HasilEksekusi::SUKSES, 'http' => $http, 'lewat' => 'bot'] + $simpan,
        ])->save();
        AuditEksekusiDraf::catat($user, $draft, ['kode' => HasilEksekusi::SUKSES, 'http' => $http, 'hasil' => $simpan]);
    }
}
