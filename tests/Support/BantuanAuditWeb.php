<?php

namespace Tests\Support;

use App\Models\AuditLog;
use App\Models\BrowserTepercaya;
use App\Models\User;
use App\Services\Auth\AuditAuth;

/**
 * Helper pemeriksaan audit dan browser tepercaya untuk tes login web:
 * jumlah/baris audit per event, hasil langkah 1, dan alasan pencabutan.
 *
 * Dipakai WebLoginTestCase dan WebBrowserTepercayaTestCase agar kueri yang
 * sama tidak disalin di kelas turunan.
 */
trait BantuanAuditWeb
{
    protected function jumlahAudit(string $event): int
    {
        return AuditLog::query()->where('event', $event)->count();
    }

    protected function auditSatu(string $event): AuditLog
    {
        return AuditLog::query()->where('event', $event)->sole();
    }

    /** @return list<string> hasil audit langkah 1 masuk web, terurut */
    protected function hasilAuditLangkah1(bool $urutanKejadian = false): array
    {
        $baris = AuditLog::query()->where('event', AuditAuth::WEB_MASUK_LANGKAH1)->orderBy('id')->get();
        $hasil = $baris->map(fn (AuditLog $log) => $log->new_values['hasil']);

        return ($urutanKejadian ? $hasil->values() : $hasil->sort()->values())->all();
    }

    /** Hasil audit langkah 1 satu-satunya untuk pengguna ini. */
    protected function hasilAuditLangkah1Untuk(User $user): string
    {
        $audit = AuditLog::query()->where('event', AuditAuth::WEB_MASUK_LANGKAH1)
            ->where('auditable_id', $user->id)->sole();

        return (string) $audit->new_values['hasil'];
    }

    /** Hasil audit langkah 1 terakhir untuk pengguna ini. */
    protected function hasilAuditLangkah1Terakhir(User $user): string
    {
        $audit = AuditLog::query()->where('event', AuditAuth::WEB_MASUK_LANGKAH1)
            ->where('auditable_id', $user->id)->latest('id')->first();

        return (string) $audit->new_values['hasil'];
    }

    /** True bila ada audit event ini yang nilai barunya memuat pasangan kunci-nilai tersebut. */
    protected function adaAuditDenganNilai(string $event, string $kunci, mixed $nilai): bool
    {
        $baris = AuditLog::query()->withoutGlobalScopes()->where('event', $event)->get();

        return $baris->contains(fn (AuditLog $log) => ($log->new_values[$kunci] ?? null) === $nilai);
    }

    /** Jenis sesi pada audit satu-satunya event ini (tanpa global scope). */
    protected function jenisAuditSatu(string $event): string
    {
        $audit = AuditLog::query()->withoutGlobalScopes()->where('event', $event)->sole();

        return (string) $audit->new_values['jenis'];
    }

    /** @return list<string> alasan pencabutan browser tepercaya yang unik */
    protected function alasanCabutBrowser(): array
    {
        $alasan = BrowserTepercaya::query()->pluck('alasan_cabut');

        return $alasan->unique()->values()->all();
    }

    /** Jumlah audit event ini untuk satu pengguna. */
    protected function jumlahAuditUntuk(string $event, int $userId): int
    {
        return AuditLog::query()->where('event', $event)->where('auditable_id', $userId)->count();
    }

    /** Seluruh audit sebagai JSON (tanpa global scope) untuk memeriksa rahasia tidak bocor. */
    protected function semuaAuditJson(): string
    {
        $semua = AuditLog::query()->withoutGlobalScopes()->get();

        return $semua->toJson();
    }

    /** Nilai `jenis` pada audit terbaru event ini. */
    protected function jenisAuditTerakhir(string $event): mixed
    {
        $log = $this->auditTerakhir($event);

        return $log->new_values['jenis'] ?? null;
    }

    /** Baris audit terbaru event ini (tanpa global scope). */
    protected function auditTerakhir(string $event): AuditLog
    {
        $kueri = AuditLog::query()->withoutGlobalScopes()->where('event', $event);

        return $kueri->latest('id')->first();
    }

    /**
     * Tidak ada nilai rahasia ini di new_values audit mana pun.
     *
     * @param  list<string>  $rahasia
     */
    protected function assertAuditTidakMemuat(array $rahasia): void
    {
        foreach (AuditLog::query()->get() as $log) {
            $isi = (string) json_encode($log->new_values);
            foreach ($rahasia as $nilai) {
                $this->assertStringNotContainsString($nilai, $isi);
            }
        }
    }
}
