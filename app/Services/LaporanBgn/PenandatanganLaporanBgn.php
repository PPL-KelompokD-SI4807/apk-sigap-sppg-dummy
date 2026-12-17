<?php

namespace App\Services\LaporanBgn;

use App\Enums\JenisLaporanBgn;
use App\Enums\Role;
use App\Models\Sppg;
use App\Models\User;
use Illuminate\Validation\ValidationException;

/** Identitas SPPG dan blok tanda tangan laporan BGN (Q-7). */
final class PenandatanganLaporanBgn
{
    /** @return array<string, string|int|null> */
    public function identitas(Sppg $sppg): array
    {
        return [
            'id' => (int) $sppg->getKey(),
            'nama' => $sppg->nama,
            'kode' => $sppg->kode,
            'id_sppg_bgn' => $sppg->id_sppg_bgn,
        ] + $this->wilayahIdentitas($sppg);
    }

    /** @return array<string, string|null> */
    private function wilayahIdentitas(Sppg $sppg): array
    {
        return [
            'kecamatan' => $sppg->kecamatan,
            'kab_kota' => $sppg->kab_kota,
            'provinsi' => $sppg->provinsi,
        ] + $this->kontakIdentitas($sppg);
    }

    /** @return array<string, string|null> */
    private function kontakIdentitas(Sppg $sppg): array
    {
        return [
            'no_va' => $sppg->no_va,
            'yayasan' => $sppg->mitra_yayasan,
        ];
    }

    /** @return list<string> kolom identitas yang belum diisi dan dipakai jenis laporan ini */
    public function identitasKurang(Sppg $sppg, JenisLaporanBgn $jenis): array
    {
        $perlu = match ($jenis) {
            JenisLaporanBgn::Porsi, JenisLaporanBgn::BulananPenerima => ['kecamatan', 'kab_kota', 'provinsi'],
            JenisLaporanBgn::Harian => ['kecamatan', 'kab_kota', 'provinsi', 'nama_ketua_yayasan'],
            default => ['id_sppg_bgn', 'kecamatan', 'kab_kota', 'provinsi', 'no_va', 'nama_ketua_yayasan'],
        };

        return array_values(array_filter($perlu, fn (string $kolom) => trim((string) $sppg->getAttribute($kolom)) === ''));
    }

    /**
     * Blok tanda tangan (Q-7): Pihak Pertama = ketua yayasan; Pihak Kedua = akuntan SPPG; Mengetahui = kepala SPPG.
     * Nama kosong bila tidak ada atau lebih dari satu pengguna (pilih lewat akuntan_id/kepala_sppg_id).
     *
     * @param  list<array<string, string>>  $peringatan
     * @return array<string, mixed>
     */
    public function penandatangan(PermintaanLaporanBgn $permintaan, OpsiSusunLaporan $opsi, array &$peringatan): array
    {
        $sppg = $permintaan->sppg;
        $akuntan = $this->calon($sppg, Role::Akuntan, $opsi->idAkuntan());
        $kepala = $this->calon($sppg, Role::KepalaSppg, $opsi->idKepalaSppg());

        foreach ([$akuntan, $kepala] as $calon) {
            if ($calon['peringatan'] !== null) {
                $peringatan[] = $calon['peringatan'];
            }
        }

        return [
            'kota' => $sppg->kab_kota,
            'tanggal' => $permintaan->akhirTeks(),
            'pihak_pertama' => $this->pihakPertama($sppg),
            'pihak_kedua' => ['jabatan' => 'Staf Akuntansi SPPG', 'nama' => $akuntan['nama'], 'kandidat' => $akuntan['kandidat']],
            'mengetahui' => ['jabatan' => 'Kepala SPPG', 'nama' => $kepala['nama'], 'kandidat' => $kepala['kandidat']],
        ];
    }

    /**
     * @return array{nama: string|null, kandidat: list<array{id: int, nama: string}>, peringatan: array{kode: string, pesan: string}|null}
     */
    private function calon(Sppg $sppg, Role $peran, ?int $pilihan): array
    {
        $parameter = $peran === Role::Akuntan ? 'akuntan_id' : 'kepala_sppg_id';
        $kandidat = $this->kandidat($sppg, $peran);

        if ($pilihan !== null) {
            $dipilih = collect($kandidat)->firstWhere('id', $pilihan);

            if ($dipilih === null) {
                throw ValidationException::withMessages([$parameter => ['Pengguna yang dipilih bukan '.strtolower($peran->label()).' aktif SPPG ini.']]);
            }

            return ['nama' => $dipilih['nama'], 'kandidat' => $kandidat, 'peringatan' => null];
        }

        if (count($kandidat) === 1) {
            return ['nama' => $kandidat[0]['nama'], 'kandidat' => $kandidat, 'peringatan' => null];
        }

        return ['nama' => null, 'kandidat' => $kandidat, 'peringatan' => $this->peringatanCalon($peran, $kandidat, $parameter)];
    }

    /** @return array<string, mixed> */
    private function pihakPertama(Sppg $sppg): array
    {
        return ['jabatan' => 'Ketua/Mewakili', 'yayasan' => $sppg->mitra_yayasan, 'nama' => $sppg->nama_ketua_yayasan];
    }

    /** @return list<array{id: int, nama: string}> */
    private function kandidat(Sppg $sppg, Role $peran): array
    {
        return User::query()
            ->where('sppg_id', $sppg->getKey())->where('role', $peran->value)->where('is_active', true)
            ->orderBy('name')->orderBy('id')->get(['id', 'name'])
            ->map(fn (User $u) => ['id' => (int) $u->getKey(), 'nama' => (string) $u->name])->all();
    }

    /**
     * @param  list<array{id: int, nama: string}>  $kandidat
     * @return array{kode: string, pesan: string}
     */
    private function peringatanCalon(Role $peran, array $kandidat, string $parameter): array
    {
        return ['kode' => 'penandatangan_'.$peran->value.(count($kandidat) === 0 ? '_kosong' : '_lebih_dari_satu'), 'pesan' => count($kandidat) === 0
            ? 'Belum ada '.$peran->label().' aktif untuk blok tanda tangan.'
            : 'Ada lebih dari satu '.$peran->label().' aktif; pilih penandatangan lewat '.$parameter.'.'];
    }

}
