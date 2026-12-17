<?php

namespace App\Http\Resources\Sppg;

use App\Http\Resources\Concerns\KolomDasar;
use App\Models\Sppg;
use App\Support\PetaHak;
use App\Support\Rbac;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Sppg */
class SppgResource extends JsonResource
{
    use KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var Sppg $sppg */
        $sppg = $this->resource;

        $user = $request->user();
        // Data keuangan/rekening hanya untuk peran yang boleh membaca modul keuangan (bukan relawan/gudang/ahli gizi).
        $keuangan = Rbac::can($user, 'keuangan', 'R');
        // F-04: nomor VA dan saldo awal disembunyikan dari investor (baca-saja; sama dengan PDF Laporan BGN).
        $rekening = $keuangan && ! $user->isInvestor();

        return [
            'id' => $sppg->id,
            'kode' => $sppg->kode,
            'id_sppg_bgn' => $sppg->id_sppg_bgn,
            'nama' => $sppg->nama,
            'alamat' => $sppg->alamat,
            'kecamatan' => $sppg->kecamatan,
            'kab_kota' => $sppg->kab_kota,
            'provinsi' => $sppg->provinsi,
            'mitra_yayasan' => $sppg->mitra_yayasan,
            'telepon' => $sppg->telepon,
            'kapasitas_porsi_harian' => $sppg->kapasitas_porsi_harian,
            'status_operasional' => $sppg->status_operasional->value,
            ...$this->capWaktu($sppg),
        ] + ($keuangan ? $this->keuangan($sppg, $user, $rekening) : []);
    }

    /** Kolom keuangan/rekening/pengaturan anggaran (hanya peran berhak baca modul keuangan). */
    private function keuangan(Sppg $sppg, mixed $user, bool $rekening): array
    {
        return [
            'nama_ketua_yayasan' => $sppg->nama_ketua_yayasan,
        ] + ($rekening ? [
            'no_va' => $sppg->no_va,
            'saldo_awal' => $sppg->saldo_awal === null ? null : (int) $sppg->saldo_awal,
            'saldo_awal_tanggal' => $sppg->saldo_awal_tanggal?->toDateString(),
        ] : []) + [
            'pengaturan_anggaran' => $sppg->pengaturanAnggaran(),
            'pengaturan_anggaran_kustom' => [
                'acuan_bahan_baku_kecil' => $sppg->acuan_bahan_baku_kecil,
                'acuan_bahan_baku_lainnya' => $sppg->acuan_bahan_baku_lainnya,
                'insentif_fasilitas_per_hari' => $sppg->insentif_fasilitas_per_hari,
                'insentif_fasilitas_maks_hari_minggu' => $sppg->insentif_fasilitas_maks_hari_minggu,
            ],
            'izin' => PetaHak::izin($user, $sppg, ['ubah_saldo_awal' => 'ubahSaldoAwal']),
        ];
    }
}
