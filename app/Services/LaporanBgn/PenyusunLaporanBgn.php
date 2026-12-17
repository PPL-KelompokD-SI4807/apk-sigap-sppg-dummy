<?php

namespace App\Services\LaporanBgn;

use App\Models\Pengeluaran;
use Carbon\CarbonImmutable;
use Illuminate\Support\Collection;

/** Helper bersama penyusun lampiran laporan BGN. */
abstract class PenyusunLaporanBgn
{
    protected const HARI = ['Minggu', 'Senin', 'Selasa', 'Rabu', 'Kamis', 'Jumat', 'Sabtu'];

    public function __construct(protected readonly AgregasiLaporanBgn $agregasi) {}

    /**
     * Hari operasional = ada produksi (porsi > 0) atau ada pengeluaran disetujui selain insentif fasilitas.
     *
     * @param  array<string, array{porsi: int, food_sample: int, uji_organoleptik: int, sumber: string}>  $perTanggal
     * @param  Collection<int, Pengeluaran>  $pengeluaran
     * @return array<string, bool> kunci = tanggal
     */
    protected function hariOperasional(array $perTanggal, Collection $pengeluaran): array
    {
        $hasil = [];

        foreach ($perTanggal as $tanggal => $d) {
            if ($d['sumber'] === 'log_produksi' && $d['porsi'] > 0) {
                $hasil[$tanggal] = true;
            }
        }

        foreach ($pengeluaran as $p) {
            if (RingkasanKeuanganService::kelompok($p) !== RingkasanKeuanganService::INSENTIF) {
                $hasil[$p->tanggal->toDateString()] = true;
            }
        }

        return $hasil;
    }

    /**
     * Bagi porsi harian menurut proporsi penerima. Bila tidak ada penerima aktif sama sekali, seluruh porsi masuk
     * `belum_terklasifikasi` agar jumlah tetap sama dengan realisasi.
     *
     * @param  array<string, int>  $jumlah
     * @return array<string, int>
     */
    protected function bagiPorsi(int $porsi, array $jumlah): array
    {
        if (array_sum($jumlah) === 0) {
            return array_fill_keys(array_keys($jumlah), 0) + [KlasifikasiPenerimaService::BELUM => 0];
        }

        return EstimasiPorsi::bagi($porsi, $jumlah);
    }

    protected function rentang(PeriodeLaporan $periode): array
    {
        $hasil = [];

        for ($t = CarbonImmutable::instance($periode->awal); $t <= $periode->akhir; $t = $t->addDay()) {
            $hasil[] = $t;
        }

        return $hasil;
    }

    protected function pesanSaldo(string $kode): array
    {
        return ['kode' => $kode, 'pesan' => match ($kode) {
            'saldo_awal_belum_diisi' => 'Saldo awal belum diisi Akuntan; dipakai 0 ditambah mutasi sebelum periode.',
            default => 'Periode dimulai sebelum tanggal saldo awal; saldo awal tidak dipakai (0).',
        }];
    }

}
