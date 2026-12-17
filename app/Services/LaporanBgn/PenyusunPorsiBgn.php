<?php

namespace App\Services\LaporanBgn;

use App\Enums\KelompokPorsiBgn;
use App\Services\PenerimaManfaat\AgregatPenerimaService;
use Carbon\CarbonImmutable;

/** Penyusun Lampiran 30a (porsi per kelompok). */
final class PenyusunPorsiBgn extends PenyusunLaporanBgn
{
    /** Total dikosongkan saat penyamaran pekan berjalan (diatur samarkanPorsi). */
    private bool $kosongkanTotal = false;

    /**
     * @param  list<array<string, string>>  $peringatan
     * @return array<string, mixed>
     */
    public function susun(KonteksLaporanBgn $konteks, array &$peringatan): array
    {
        [$sppg, $awal, $akhir, $samarkan] = [$konteks->sppg, $konteks->awal(), $konteks->akhir(), $konteks->samarkan];
        $sppgId = $konteks->sppgId();
        $pengaturan = $sppg->pengaturanAnggaran();
        $perTanggal = $this->agregasi->porsi->perTanggal($sppgId, $awal, $akhir);
        $jumlah = $this->agregasi->penerima->per15Kelompok($sppgId);

        $tabel = $this->tabelMentah($konteks, $perTanggal, $jumlah);
        $totalPeriode = ['porsi' => 0, 'biaya' => 0];

        $hasil = $this->barisTampil($tabel, $jumlah, $pengaturan);

        $penyamaran = ['diterapkan' => false, 'ambang_k' => null, 'penanda' => null];

        if ($samarkan) {
            $penyamaran = $this->samarkanPorsi($hasil, $jumlah);
        }

        foreach ($hasil as &$t) {
            $t['total'] = $this->totalPekan($t['baris'], $t['hari']);
            $totalPeriode['porsi'] += $t['total']['total_porsi'];
            $totalPeriode['biaya'] += $t['total']['total_biaya'];
        }
        unset($t);

        if (($jumlah[KlasifikasiPenerimaService::BELUM] ?? 0) > 0 && ! $samarkan) {
            $peringatan[] = ['kode' => 'penerima_belum_terklasifikasi', 'pesan' => $jumlah[KlasifikasiPenerimaService::BELUM].' penerima aktif belum terklasifikasi (jenjang/kelompok belum lengkap); porsinya dicatat terpisah, tidak ditebak.'];
        }

        return [
            'catatan_estimasi' => 'Porsi per kelompok adalah estimasi (proporsi penerima aktif per kelompok x realisasi porsi harian). Food Sample dan Uji Organoleptik adalah porsi tercatat.',
            'anggaran' => ['acuan_bahan_baku_kecil' => $pengaturan['acuan_bahan_baku_kecil'], 'acuan_bahan_baku_lainnya' => $pengaturan['acuan_bahan_baku_lainnya']],
            'tabel' => $hasil,
            'total_periode' => ['porsi' => $totalPeriode['porsi'], 'biaya' => $totalPeriode['biaya']],
            'penyamaran' => $penyamaran,
        ];
    }

    /**
     * Tabel mentah per pekan: alokasi porsi harian per kelompok beserta biayanya.
     *
     * @param  array<string, mixed>  $perTanggal
     * @param  array<string, int>  $jumlah
     * @param  array<string, int>  $pengaturan
     * @return list<array<string, mixed>>
     */
    private function tabelMentah(KonteksLaporanBgn $konteks, array $perTanggal, array $jumlah): array
    {
        $pengaturan = $konteks->sppg->pengaturanAnggaran();
        $kolom = $this->hariPerPekan($konteks, $perTanggal);

        $kunciKelompok = array_map(fn (KelompokPorsiBgn $k) => $k->value, KelompokPorsiBgn::cases());
        $kunciKelompok[] = KlasifikasiPenerimaService::BELUM;
        $anggaran = fn (string $kunci): int => KelompokPorsiBgn::tryFrom($kunci)?->kecil() === true
            ? $pengaturan['acuan_bahan_baku_kecil'] : $pengaturan['acuan_bahan_baku_lainnya'];

        $tabel = [];

        foreach ($kolom as $pekan => $hari) {
            $baris = array_fill_keys($kunciKelompok, []);

            foreach ($hari as $t) {
                $d = $perTanggal[$t->toDateString()] ?? ['porsi' => 0, 'food_sample' => 0, 'uji_organoleptik' => 0];
                $alokasi = $this->bagiPorsi((int) $d['porsi'], $jumlah);
                $alokasi[KelompokPorsiBgn::FoodSample->value] = (int) $d['food_sample'];
                $alokasi[KelompokPorsiBgn::UjiOrganoleptik->value] = (int) $d['uji_organoleptik'];

                foreach ($kunciKelompok as $kunci) {
                    $p = $alokasi[$kunci] ?? 0;
                    $baris[$kunci][$t->toDateString()] = ['tanggal' => $t->toDateString(), 'porsi' => $p, 'biaya' => $p * $anggaran($kunci)];
                }
            }

            $tabel[] = ['pekan_mulai' => $pekan, 'hari' => $hari, 'baris' => $baris];
        }

        return $tabel;
    }

    /**
     * Baris yang ditampilkan: 15 kelompok baku + "belum terklasifikasi" bila ada isinya.
     *
     * @param  list<array<string, mixed>>  $tabel
     * @param  array<string, int>  $jumlah
     * @param  array<string, int>  $pengaturan
     * @return list<array<string, mixed>>
     */
    private function barisTampil(array $tabel, array $jumlah, array $pengaturan): array
    {
        $kunciKelompok = array_map(fn (KelompokPorsiBgn $k) => $k->value, KelompokPorsiBgn::cases());
        $kunciKelompok[] = KlasifikasiPenerimaService::BELUM;
        $anggaran = fn (string $kunci): int => KelompokPorsiBgn::tryFrom($kunci)?->kecil() === true
            ? $pengaturan['acuan_bahan_baku_kecil'] : $pengaturan['acuan_bahan_baku_lainnya'];

        $hasil = [];

        foreach ($tabel as $t) {
            $rows = [];

            foreach ($kunciKelompok as $kunci) {
                $perHari = array_values($t['baris'][$kunci]);
                $totalPorsi = array_sum(array_column($perHari, 'porsi'));

                if ($kunci === KlasifikasiPenerimaService::BELUM && $totalPorsi === 0 && ($jumlah[$kunci] ?? 0) === 0) {
                    continue;
                }

                $kelompok = KelompokPorsiBgn::tryFrom($kunci);
                $rows[] = [
                    'kelompok' => $kunci,
                    'label' => $kelompok?->label() ?? 'Belum terklasifikasi',
                    'anggaran_per_porsi' => $anggaran($kunci),
                    'estimasi' => $kelompok === null || ! $kelompok->porsiLangsung(),
                    'per_hari' => $perHari,
                    'total_porsi' => $totalPorsi,
                    'total_biaya' => array_sum(array_column($perHari, 'biaya')),
                    'penanda' => null,
                ];
            }

            $hasil[] = ['pekan_mulai' => $t['pekan_mulai'], 'hari' => array_map(fn (CarbonImmutable $h) => ['tanggal' => $h->toDateString(), 'hari' => self::HARI[$h->dayOfWeek]], $t['hari']), 'baris' => $rows];
        }

        return $hasil;
    }

    private function hariPerPekan(KonteksLaporanBgn $konteks, array $perTanggal): array
    {
        $kolom = [];

        foreach ($this->rentang($konteks->periode) as $t) {
            $d = $perTanggal[$t->toDateString()] ?? null;
            $ada = $d !== null && ($d['porsi'] + $d['food_sample'] + $d['uji_organoleptik']) > 0;

            if ($t->dayOfWeekIso <= 5 || $ada) {
                $kolom[$t->startOfWeek()->toDateString()][] = $t;
            }
        }

        return $kolom;
    }

    /**
     * Penyamaran investor (ADR k=5): kelompok dengan 1..k-1 penerima aktif (dan sel pelengkap) digabung ke satu baris
     * "digabung". Bila hasil gabungan masih dapat dihitung dari total (tak ada sel pelengkap), baris gabungan dan
     * total dikosongkan (null + penanda).
     *
     * @param  list<array<string, mixed>>  $tabel
     * @param  array<string, int>  $jumlah
     * @return array{diterapkan: bool, ambang_k: int, penanda: string}
     */
    private function samarkanPorsi(array &$tabel, array $jumlah): array
    {
        $k = AgregatPenerimaService::ambang();
        $penanda = '<'.$k;
        [$tersamar, $kosongkanTotal] = $this->kunciTersamar($jumlah, $k);

        if ($tersamar === []) {
            return ['diterapkan' => true, 'ambang_k' => $k, 'penanda' => $penanda];
        }

        $this->kosongkanTotal = $kosongkanTotal;

        foreach ($tabel as &$t) {
            $t['baris'] = $this->gabungPekan($t['baris'], $tersamar, $k);
        }
        unset($t);

        return ['diterapkan' => true, 'ambang_k' => $k, 'penanda' => $penanda];
    }

    /**
     * Kunci kelompok yang disamarkan dan apakah total harus dikosongkan.
     *
     * @param  array<string, int>  $jumlah
     * @return array{0: array<string, bool>, 1: bool}
     */
    private function kunciTersamar(array $jumlah, int $k): array
    {
        $aktif = array_sum($jumlah);
        $kunci = array_keys($jumlah);
        $kecilSemua = $aktif > 0 && $aktif < $k;

        [$topeng, $kosongkanTotal] = AgregatPenerimaService::topengTabel(array_values($jumlah), $k, true);
        $tersamar = [];

        foreach ($kunci as $i => $nama) {
            if ($kecilSemua || $topeng[$i]) {
                $tersamar[$nama] = true;
            }
        }

        return [$tersamar, $kosongkanTotal];
    }

    /**
     * Gabung baris tersamar satu pekan menjadi satu baris "digabung".
     *
     * @param  list<array<string, mixed>>  $barisPekan
     * @param  array<string, bool>  $tersamar
     * @return list<array<string, mixed>>
     */
    private function gabungPekan(array $barisPekan, array $tersamar, int $k): array
    {
        $penanda = '<'.$k;
        $kosongkanTotal = $this->kosongkanTotal;
        $terlihat = [];
        $gabung = null;

        foreach ($barisPekan as $baris) {
            if (! isset($tersamar[$baris['kelompok']])) {
                $terlihat[] = $baris;

                continue;
            }

            $gabung ??= ['kelompok' => 'digabung', 'label' => "Kelompok lain (digabung, penerima < {$k})", 'anggaran_per_porsi' => null, 'estimasi' => true, 'per_hari' => [], 'total_porsi' => 0, 'total_biaya' => 0, 'penanda' => $penanda];

            foreach ($baris['per_hari'] as $i => $h) {
                $gabung['per_hari'][$i] ??= ['tanggal' => $h['tanggal'], 'porsi' => 0, 'biaya' => 0];
                $gabung['per_hari'][$i]['porsi'] += $h['porsi'];
                $gabung['per_hari'][$i]['biaya'] += $h['biaya'];
            }

            $gabung['total_porsi'] += $baris['total_porsi'];
            $gabung['total_biaya'] += $baris['total_biaya'];
        }

        if ($gabung !== null) {
            if ($kosongkanTotal) {
                $gabung['per_hari'] = array_map(fn (array $h) => ['tanggal' => $h['tanggal'], 'porsi' => null, 'biaya' => null], $gabung['per_hari']);
                $gabung['total_porsi'] = null;
                $gabung['total_biaya'] = null;
            }

            $terlihat[] = $gabung;
        }

        return $terlihat;
    }

    /**
     * @param  list<array<string, mixed>>  $baris
     * @param  list<array{tanggal: string, hari: string}>  $hari
     * @return array<string, mixed>
     */
    private function totalPekan(array $baris, array $hari): array
    {
        $disembunyikan = false;
        $perHari = array_map(fn (array $h) => ['tanggal' => $h['tanggal'], 'porsi' => 0, 'biaya' => 0], $hari);

        foreach ($baris as $b) {
            if ($b['total_porsi'] === null) {
                $disembunyikan = true;
            }
        }

        // Total disembunyikan bila baris gabungan dikosongkan (nilai gabungan dapat dihitung dari total).
        if ($disembunyikan) {
            return ['per_hari' => array_map(fn (array $h) => ['tanggal' => $h['tanggal'], 'porsi' => null, 'biaya' => null], $perHari), 'total_porsi' => null, 'total_biaya' => null, 'penanda' => '<'.AgregatPenerimaService::ambang()];
        }

        foreach ($baris as $b) {
            foreach ($b['per_hari'] as $i => $h) {
                $perHari[$i]['porsi'] += $h['porsi'];
                $perHari[$i]['biaya'] += $h['biaya'];
            }
        }

        return ['per_hari' => $perHari, 'total_porsi' => array_sum(array_column($perHari, 'porsi')), 'total_biaya' => array_sum(array_column($perHari, 'biaya')), 'penanda' => null];
    }

}
