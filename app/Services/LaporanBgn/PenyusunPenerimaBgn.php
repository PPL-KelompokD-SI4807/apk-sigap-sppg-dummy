<?php

namespace App\Services\LaporanBgn;

use App\Enums\BarisSasaranBgn;
use Carbon\CarbonImmutable;

/** Penyusun Lampiran 30d-C (penerima bulanan). */
final class PenyusunPenerimaBgn extends PenyusunLaporanBgn
{
    /**
     * @param  list<array<string, string>>  $peringatan
     * @return array<string, mixed>
     */
    public function susun(KonteksLaporanBgn $konteks, array &$peringatan): array
    {
        $jumlah = $this->agregasi->penerima->perBarisSasaran($konteks->sppgId());
        $perTanggal = $this->agregasi->porsi->perTanggal($konteks->sppgId(), $konteks->awal(), $konteks->akhir());

        if ($jumlah[KlasifikasiPenerimaService::BELUM] > 0) {
            $peringatan[] = ['kode' => 'penerima_belum_terklasifikasi', 'pesan' => $jumlah[KlasifikasiPenerimaService::BELUM].' penerima aktif belum terklasifikasi (jenjang/kelompok belum lengkap); porsinya dicatat di kolom terpisah, tidak ditebak.'];
        }

        [$hari, $total] = $this->hari($konteks, $perTanggal, $jumlah);

        return [
            'catatan_estimasi' => 'Porsi per kelompok adalah estimasi (proporsi penerima aktif per kelompok x realisasi porsi harian).',
            'kolom' => [
                'peserta_didik' => $this->kolomLabel(true),
                'non_peserta_didik' => $this->kolomLabel(false),
            ],
            'hari' => $hari,
            'total_bulan' => $this->totalBulan($total),
        ];
    }

    /**
     * Baris harian dan total bulan per baris sasaran.
     *
     * @param  array<string, mixed>  $perTanggal
     * @param  array<string, int>  $jumlah
     * @return array{0: list<array<string, mixed>>, 1: array<string, int>}
     */
    private function hari(KonteksLaporanBgn $konteks, array $perTanggal, array $jumlah): array
    {
        $total = array_fill_keys(BarisSasaranBgn::values(), 0) + [KlasifikasiPenerimaService::BELUM => 0, 'total' => 0];
        $hari = [];

        foreach ($this->rentang($konteks->periode) as $t) {
            $d = $perTanggal[$t->toDateString()] ?? null;
            $porsi = $d['porsi'] ?? 0;
            $alokasi = $this->bagiPorsi($porsi, $jumlah);

            foreach ($alokasi as $kunci => $n) {
                $total[$kunci] += $n;
            }
            $total['total'] += $porsi;

            $hari[] = $this->barisHari($t, $d, $alokasi) + ['total' => $porsi];
        }

        return [$hari, $total];
    }

    /**
     * @param  array<string, mixed>|null  $d  data produksi tanggal itu
     * @param  array<string, int>  $alokasi
     * @return array<string, mixed>
     */
    private function barisHari(CarbonImmutable $t, ?array $d, array $alokasi): array
    {
        return [
            'hari' => self::HARI[$t->dayOfWeek],
            'tanggal' => $t->toDateString(),
            'ket' => $d === null ? 'tidak_ada_produksi' : ($d['sumber'] === 'log_produksi' ? 'produksi' : 'rencana_distribusi'),
            'peserta_didik' => $this->kolomPorsi($alokasi, true),
            'non_peserta_didik' => $this->kolomPorsi($alokasi, false),
            'belum_terklasifikasi' => $alokasi[KlasifikasiPenerimaService::BELUM],
        ];
    }

    /**
     * @param  array<string, int>  $total
     * @return array<string, mixed>
     */
    private function totalBulan(array $total): array
    {
        return [
            'peserta_didik' => $this->kolomPorsi($total, true),
            'non_peserta_didik' => $this->kolomPorsi($total, false),
            'belum_terklasifikasi' => $total[KlasifikasiPenerimaService::BELUM],
            'total' => $total['total'],
        ];
    }

    /**
     * Kolom porsi per baris sasaran peserta didik atau non-peserta didik.
     *
     * @param  array<string, int>  $nilai  alokasi harian atau total bulan
     * @return list<array{baris: string, porsi: int}>
     */
    private function kolomPorsi(array $nilai, bool $pesertaDidik): array
    {
        return array_map(
            fn (BarisSasaranBgn $b) => ['baris' => $b->value, 'porsi' => $nilai[$b->value]],
            $this->kolomSasaran($pesertaDidik),
        );
    }

    /** @return list<array{baris: string, label: string}> */
    private function kolomLabel(bool $pesertaDidik): array
    {
        return array_map(
            fn (BarisSasaranBgn $b) => ['baris' => $b->value, 'label' => $b->label()],
            $this->kolomSasaran($pesertaDidik),
        );
    }

    /** @return list<BarisSasaranBgn> */
    private function kolomSasaran(bool $pesertaDidik): array
    {
        return array_values(array_filter(
            BarisSasaranBgn::cases(),
            fn (BarisSasaranBgn $b) => $b->pesertaDidik() === $pesertaDidik,
        ));
    }
}
