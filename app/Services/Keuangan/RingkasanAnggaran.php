<?php

namespace App\Services\Keuangan;

use App\Enums\KategoriPengeluaran;
use App\Enums\StatusPersetujuanPengeluaran;
use App\Models\PencairanDana;
use App\Models\Pengeluaran;
use App\Models\Scopes\SppgScope;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Agregasi ringkasan anggaran per periode. Definisi (konsisten dengan DailySummaryService):
 * anggaran = Sum(pencairan_danas.nominal) periode tsb; terpakai = Sum(pengeluarans.nominal)
 * dengan tanggal di bulan tsb DAN status_persetujuan = disetujui (R-06b-2).
 */
final class RingkasanAnggaran
{
    public const POLA_PERIODE = '/^\d{4}-(0[1-9]|1[0-2])$/';

    public function zona(): string
    {
        return (string) config('operasional.timezone', 'Asia/Jakarta');
    }

    /**
     * @return array{periode: string, anggaran: int, terpakai: int, sisa: int, persen: float|null, status: string,
     *               jumlah_pencairan: int, jumlah_pengeluaran: int, jumlah_melebihi_anggaran: int,
     *               menunggu_persetujuan: array{jumlah: int, nominal: int},
     *               per_kategori: list<array{kategori: string, label: string, nominal: int, jumlah: int, persen: float|null}>}
     */
    public function ringkasan(int $sppgId, string $periode): array
    {
        [$awal, $akhir] = $this->rentang($periode);

        $pencairan = PencairanDana::query()->withoutGlobalScope(SppgScope::class)
            ->where('sppg_id', $sppgId)->where('periode', $periode);
        $semua = fn () => Pengeluaran::query()->withoutGlobalScope(SppgScope::class)
            ->where('sppg_id', $sppgId)->whereDate('tanggal', '>=', $awal)->whereDate('tanggal', '<=', $akhir);
        // R-06b-2: hanya pengeluaran yang sudah disetujui yang dihitung ke serapan anggaran.
        $pengeluaran = fn () => $semua()->where('status_persetujuan', StatusPersetujuanPengeluaran::Disetujui->value);
        $menunggu = fn () => $semua()->where('status_persetujuan', StatusPersetujuanPengeluaran::Diajukan->value);

        $anggaran = Rupiah::bulat((clone $pencairan)->sum('nominal'));
        $terpakai = Rupiah::bulat($pengeluaran()->sum('nominal'));

        return [
            'periode' => $periode,
            'anggaran' => $anggaran,
            'terpakai' => $terpakai,
            'sisa' => $anggaran - $terpakai,
            'persen' => $this->persen($terpakai, $anggaran),
            'status' => $this->status($terpakai, $anggaran),
            'jumlah_pencairan' => (clone $pencairan)->count(),
            'jumlah_pengeluaran' => $pengeluaran()->count(),
            'jumlah_melebihi_anggaran' => $pengeluaran()->where('melebihi_anggaran', true)->count(),
            'menunggu_persetujuan' => [
                'jumlah' => $menunggu()->count(),
                'nominal' => Rupiah::bulat($menunggu()->sum('nominal')),
            ],
            'per_kategori' => $this->perKategori($pengeluaran, $terpakai),
        ];
    }

    public function persen(int $terpakai, int $anggaran): ?float
    {
        return $anggaran > 0 ? round($terpakai * 100 / $anggaran, 2) : null;
    }

    public function status(int $terpakai, int $anggaran): string
    {
        return match (true) {
            $anggaran <= 0 => $terpakai > 0 ? 'melampaui' : 'belum_ada_anggaran',
            $terpakai > $anggaran => 'melampaui',
            $terpakai === $anggaran => 'habis',
            $terpakai * 100 >= $anggaran * (int) config('operasional.keuangan.ambang_peringatan_persen', 80) => 'peringatan',
            default => 'aman',
        };
    }

    /**
     * @param  callable(): Builder  $pengeluaran
     * @return list<array{kategori: string, label: string, nominal: int, jumlah: int, persen: ?float}>
     */
    private function perKategori(callable $pengeluaran, int $terpakai): array
    {
        $perKategori = [];
        $baris = $pengeluaran()->toBase()->selectRaw('kategori, sum(nominal) as total, count(*) as jumlah')->groupBy('kategori')->get()->keyBy('kategori');

        foreach (KategoriPengeluaran::cases() as $kategori) {
            $nominal = Rupiah::bulat($baris[$kategori->value]->total ?? 0);
            $perKategori[] = [
                'kategori' => $kategori->value,
                'label' => $kategori->label(),
                'nominal' => $nominal,
                'jumlah' => (int) ($baris[$kategori->value]->jumlah ?? 0),
                'persen' => $terpakai > 0 ? round($nominal * 100 / $terpakai, 2) : null,
            ];
        }

        return $perKategori;
    }

    /** @return array{0: string, 1: string} */
    private function rentang(string $periode): array
    {
        if (preg_match(self::POLA_PERIODE, $periode) !== 1) {
            throw ValidationException::withMessages(['periode' => ['Periode harus berformat YYYY-MM.']]);
        }

        $awal = Carbon::createFromFormat('Y-m-d', $periode.'-01', $this->zona())->startOfDay();

        return [$awal->toDateString(), $awal->copy()->endOfMonth()->toDateString()];
    }
}
