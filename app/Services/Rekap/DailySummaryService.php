<?php

namespace App\Services\Rekap;

use App\Enums\StatusKirim;
use App\Events\RekapHarianDibuat;
use App\Models\RekapHarian;
use App\Models\Scopes\SppgScope;
use App\Models\Sppg;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\UniqueConstraintViolationException;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Throwable;

/**
 * Agregasi Laporan Rekapitulasi Harian Operasional per SPPG (FR-13).
 *
 * Seluruh query memakai filter sppg_id eksplisit (bukan scope pengguna login) sehingga aman dari
 * scheduler/console maupun permintaan Kepala SPPG. Bagian produksi/mutu ada di
 * BagianProduksiRekap; distribusi/stok/keuangan/keluhan di BagianOperasionalRekap. Keuangan
 * dibaca langsung dari PencairanDana dan Pengeluaran (tidak bergantung pada BudgetService):
 * periode = bulan tanggal rekap (Y-m), pencairan = periode itu dengan tanggal_cair <= tanggal
 * rekap, pengeluaran = sejak awal bulan sampai tanggal rekap, sisa = pencairan - pengeluaran,
 * serapan = pengeluaran / pencairan * 100.
 */
class DailySummaryService
{
    private readonly BagianProduksiRekap $bagianProduksi;

    private readonly BagianOperasionalRekap $bagianOperasional;

    public function __construct()
    {
        $this->bagianProduksi = new BagianProduksiRekap;
        $this->bagianOperasional = new BagianOperasionalRekap;
    }

    public function zona(): string
    {
        return KueriRekap::zona();
    }

    public function hariIni(): Carbon
    {
        return Carbon::now($this->zona())->startOfDay();
    }

    public function parseTanggal(CarbonInterface|string|null $tanggal): Carbon
    {
        if ($tanggal === null) {
            return $this->hariIni();
        }

        return ($tanggal instanceof CarbonInterface
            ? Carbon::instance($tanggal)->setTimezone($this->zona())
            : Carbon::createFromFormat('Y-m-d', $tanggal, $this->zona()))->startOfDay();
    }

    /**
     * Hitung ringkasan satu hari (tidak menyimpan).
     *
     * @return array<string, mixed>
     */
    public function hitung(int $sppgId, CarbonInterface|string|null $tanggal = null): array
    {
        $t = $this->parseTanggal($tanggal);

        return [
            'tanggal' => $t->toDateString(),
            'sppg_id' => $sppgId,
            ...$this->bagianProduksi->produksi($sppgId, $t),
            'distribusi' => $this->bagianOperasional->distribusi($sppgId, $t),
            'stok' => $this->bagianOperasional->stok($sppgId, $t),
            'keuangan' => $this->bagianOperasional->keuangan($sppgId, $t),
            'keluhan' => $this->bagianOperasional->keluhan($sppgId, $t),
        ];
    }

    /** Susun (atau susun ulang) snapshot. Idempoten per (sppg_id, tanggal). */
    public function susun(int $sppgId, CarbonInterface|string|null $tanggal = null, ?OpsiSusunRekap $opsi = null): RekapHarian
    {
        $t = $this->parseTanggal($tanggal);
        $snapshot = new SnapshotRekap($t, $this->hitung($sppgId, $t), $opsi ?? new OpsiSusunRekap);
        $simpan = fn () => $this->simpanSnapshot($sppgId, $snapshot);

        try {
            return $simpan();
        } catch (UniqueConstraintViolationException) {
            // Dua penyusun bersamaan: yang kalah mengulang sebagai pembaruan.
            return $simpan();
        }
    }

    /**
     * Kirim ulang rekap tersimpan: status kirim kembali "menunggu", dikirim_pada dikosongkan, lalu RekapHarianDibuat
     * dipancarkan (listener notifikasi mengirim ke penerima rekap). Dipakai REST (POST /rekap-harian/{id}/kirim-ulang)
     * dan Bot (R-02 PR-3). Otorisasi (Policy `update`) dan pembatasan tambahan jalur Bot menjadi tanggung jawab pemanggil.
     */
    public function kirimUlang(RekapHarian $rekap): RekapHarian
    {
        DB::transaction(function () use ($rekap): void {
            $rekap->forceFill(['status_kirim' => StatusKirim::Menunggu, 'dikirim_pada' => null])->save();
            event(RekapHarianDibuat::dari($rekap));
        });

        return $rekap;
    }

    /**
     * Susun rekap untuk semua SPPG aktif (scheduler 17:00 WIB). Kegagalan satu SPPG tidak
     * menghentikan yang lain.
     *
     * @return array{berhasil: list<RekapHarian>, gagal: array<int, string>}
     */
    public function susunSemuaSppgAktif(CarbonInterface|string|null $tanggal = null, ?int $hanyaSppgId = null): array
    {
        $hasil = ['berhasil' => [], 'gagal' => []];

        foreach ($this->sppgAktif($hanyaSppgId) as $sppg) {
            try {
                $hasil['berhasil'][] = $this->susun((int) $sppg->id, $tanggal);
            } catch (Throwable $e) {
                report($e);
                Log::warning('Rekap harian gagal disusun', ['sppg_id' => $sppg->id, 'galat' => $e::class]);
                $hasil['gagal'][(int) $sppg->id] = $e::class;
            }
        }

        return $hasil;
    }

    private function simpanSnapshot(int $sppgId, SnapshotRekap $snapshot): RekapHarian
    {
        return DB::transaction(function () use ($sppgId, $snapshot) {
            $rekap = $this->rekapTerkunci($sppgId, $snapshot->tanggal) ?? $this->rekapBaru($sppgId, $snapshot);
            $this->isiSnapshot($rekap, $snapshot);
            $this->catatanSnapshot($rekap, $snapshot->opsi);
            $rekap->save();

            return $rekap;
        });
    }

    private function rekapBaru(int $sppgId, SnapshotRekap $snapshot): RekapHarian
    {
        $rekap = new RekapHarian;
        $rekap->forceFill(['sppg_id' => $sppgId, 'status_kirim' => StatusKirim::Menunggu]);
        $rekap->tanggal = $snapshot->tanggal->toDateString();

        return $rekap;
    }

    private function isiSnapshot(RekapHarian $rekap, SnapshotRekap $snapshot): void
    {
        $rekap->ringkasan = $snapshot->ringkasan;
        $rekap->forceFill(['disusun_oleh' => $snapshot->idPenyusun()]);
    }

    private function catatanSnapshot(RekapHarian $rekap, OpsiSusunRekap $opsi): void
    {
        $rekap->disusun_pada = Carbon::now($this->zona());

        if ($opsi->setCatatan) {
            $rekap->catatan = $opsi->catatan;
        }
    }

    private function rekapTerkunci(int $sppgId, Carbon $t): ?RekapHarian
    {
        return RekapHarian::query()->withoutGlobalScope(SppgScope::class)
            ->where('sppg_id', $sppgId)->whereDate('tanggal', $t->toDateString())
            ->lockForUpdate()->first();
    }

    /** @return Collection<int, Sppg> */
    private function sppgAktif(?int $hanyaSppgId): Collection
    {
        return Sppg::query()->aktif()
            ->when($hanyaSppgId !== null, fn (Builder $q) => $q->whereKey($hanyaSppgId))
            ->orderBy('id')->get(['id']);
    }
}
