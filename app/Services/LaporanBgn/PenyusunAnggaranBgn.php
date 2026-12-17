<?php

namespace App\Services\LaporanBgn;

use App\Models\Pengeluaran;
use Illuminate\Support\Collection;

/**
 * Penyusun Lampiran 30d-B (rincian anggaran). Baris, saldo berjalan, dan nomor urut
 * disimpan sebagai state penyusunan; satu instance untuk satu pemanggilan susun().
 */
final class PenyusunAnggaranBgn extends PenyusunLaporanBgn
{
    /** @var list<array<string, mixed>> */
    private array $baris = [];

    private int $saldo = 0;

    private int $no = 0;

    private bool $samarkan = false;

    /**
     * @param  list<array<string, string>>  $peringatan
     * @return array<string, mixed>
     */
    public function susun(KonteksLaporanBgn $konteks, array &$peringatan): array
    {
        [$sppg, $awal, $akhir] = [$konteks->sppg, $konteks->awal(), $konteks->akhir()];
        $saldoAwal = $this->agregasi->keuangan->saldoAwalPeriode($sppg, $awal);

        if ($saldoAwal['peringatan'] !== null) {
            $peringatan[] = $this->pesanSaldo($saldoAwal['peringatan']);
        }

        $pencairan = $this->agregasi->keuangan->pencairan($konteks->sppgId(), $awal, $akhir);
        $pengeluaran = $this->agregasi->keuangan->pengeluaran($konteks->sppgId(), $awal, $akhir);

        $this->samarkan = $konteks->samarkan;
        $this->mulai($konteks, $saldoAwal['saldo']);
        $masukTotal = $this->barisPenerimaan($pencairan);
        [$keluarTotal, $subtotal] = $this->barisPembelanjaan($pengeluaran);

        return [
            'saldo_awal' => $saldoAwal['saldo'],
            'baris' => $this->baris,
            'total' => ['dana_masuk' => $masukTotal, 'dana_keluar' => $keluarTotal, 'saldo_akhir' => $this->saldo],
            'subtotal_pengeluaran' => ['bahan_baku' => $subtotal[RingkasanKeuanganService::BB], 'operasional' => $subtotal[RingkasanKeuanganService::OPS], 'insentif_fasilitas' => $subtotal[RingkasanKeuanganService::INSENTIF]],
            'catatan_kaki' => '*dibuat dari tanggal awal sampai dengan akhir bulan',
        ];
    }

    private function mulai(KonteksLaporanBgn $konteks, int $saldoAwal): void
    {
        $this->no = 0;
        $this->saldo = $saldoAwal;
        $this->baris = [[
            'no' => ++$this->no, 'tipe' => 'saldo_awal', 'kelompok' => null, 'tanggal' => $konteks->awal()->toDateString(), 'perihal' => 'Penerimaan Saldo Awal',
            'dana_masuk' => $saldoAwal, 'dana_keluar' => null, 'saldo' => $this->saldo, 'keterangan' => null,
        ]];
    }

    /** Baris penerimaan dana; mengembalikan total dana masuk. */
    private function barisPenerimaan(Collection $pencairan): int
    {
        $masukTotal = 0;

        foreach ($pencairan as $c) {
            $nominal = RingkasanKeuanganService::rupiah($c->nominal);
            $this->saldo += $nominal;
            $masukTotal += $nominal;
            $this->baris[] = [
                'no' => ++$this->no, 'tipe' => 'penerimaan', 'kelompok' => null, 'tanggal' => $c->tanggal_cair->toDateString(), 'perihal' => 'Penerimaan Dana',
                'dana_masuk' => $nominal, 'dana_keluar' => null, 'saldo' => $this->saldo, 'keterangan' => $this->samarkan ? null : $c->sumber_dana,
            ];
        }

        return $masukTotal;
    }

    /**
     * Baris pembelanjaan per kelompok; mengembalikan [total keluar, subtotal per kelompok].
     *
     * @param  Collection<int, Pengeluaran>  $pengeluaran
     * @return array{0: int, 1: array<string, int>}
     */
    private function barisPembelanjaan(Collection $pengeluaran): array
    {
        $this->baris[] = ['no' => null, 'tipe' => 'judul', 'kelompok' => null, 'tanggal' => null, 'perihal' => 'Pembelanjaan:', 'dana_masuk' => null, 'dana_keluar' => null, 'saldo' => null, 'keterangan' => null];

        $judul = [
            RingkasanKeuanganService::BB => 'Bahan Baku Pangan',
            RingkasanKeuanganService::OPS => 'Biaya Operasional',
            RingkasanKeuanganService::INSENTIF => 'Insentif Fasilitas SPPG',
        ];
        $keluarTotal = 0;
        $subtotal = [];

        foreach ($judul as $kelompok => $teks) {
            [$keluar, $subtotal[$kelompok]] = $this->barisKelompok($pengeluaran, $kelompok, $teks);
            $keluarTotal += $keluar;
        }

        return [$keluarTotal, $subtotal];
    }

    /**
     * Satu subkelompok pembelanjaan; mengembalikan [total kelompok, subtotal kelompok].
     *
     * @param  Collection<int, Pengeluaran>  $pengeluaran
     * @return array{0: int, 1: int}
     */
    private function barisKelompok(Collection $pengeluaran, string $kelompok, string $teks): array
    {
        $subtotal = 0;
        $indeksJudul = count($this->baris);
        $this->baris[] = ['no' => null, 'tipe' => 'subkelompok', 'kelompok' => $kelompok, 'tanggal' => null, 'perihal' => $teks, 'dana_masuk' => null, 'dana_keluar' => null, 'saldo' => null, 'keterangan' => null, 'subtotal' => 0];

        foreach ($pengeluaran as $p) {
            if (RingkasanKeuanganService::kelompok($p) !== $kelompok) {
                continue;
            }

            $subtotal += $this->barisPengeluaran($p, $kelompok, $teks);
        }

        $this->baris[$indeksJudul]['subtotal'] = $subtotal;

        return [$subtotal, $subtotal];
    }

    /** Satu baris pengeluaran; mengembalikan nominalnya dan mengurangi saldo berjalan. */
    private function barisPengeluaran(Pengeluaran $p, string $kelompok, string $teks): int
    {
        $nominal = RingkasanKeuanganService::rupiah($p->nominal);
        $this->saldo -= $nominal;
        [$sub, $ket] = $kelompok === RingkasanKeuanganService::OPS ? RingkasanKeuanganService::subOperasional($p) : [$p->sub_kategori, null];
        $label = $kelompok === RingkasanKeuanganService::OPS ? $sub->label() : $teks;
        $this->baris[] = [
            'no' => ++$this->no, 'tipe' => 'pengeluaran', 'kelompok' => $kelompok, 'tanggal' => $p->tanggal->toDateString(),
            // Peran agregat tidak menerima teks bebas (dapat memuat nama orang): label baku saja.
            'perihal' => $this->samarkan || trim((string) $p->uraian) === '' ? $label : (string) $p->uraian,
            'dana_masuk' => null, 'dana_keluar' => $nominal, 'saldo' => $this->saldo,
            'keterangan' => $kelompok === RingkasanKeuanganService::OPS ? trim($label.($ket !== null ? " (kategori lama: {$ket})" : '')) : null,
        ];

        return $nominal;
    }
}
