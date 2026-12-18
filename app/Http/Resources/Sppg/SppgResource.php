<?php

namespace App\Http\Resources\Sppg;

use App\Models\Sppg;
use App\Support\PetaHak;
use App\Support\Rbac;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/** @mixin Sppg */
class SppgResource extends JsonResource
{
    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        $user = $request->user();
        // Data keuangan/rekening hanya untuk peran yang boleh membaca modul keuangan (bukan relawan/gudang/ahli gizi).
        $keuangan = Rbac::can($user, 'keuangan', 'R');
        // F-04: nomor VA dan saldo awal disembunyikan dari investor (baca-saja; sama dengan PDF Laporan BGN).
        $rekening = $keuangan && ! $user->isInvestor();

        return [
            'id' => $this->id,
            'kode' => $this->kode,
            'id_sppg_bgn' => $this->id_sppg_bgn,
            'nama' => $this->nama,
            'alamat' => $this->alamat,
            'kecamatan' => $this->kecamatan,
            'kab_kota' => $this->kab_kota,
            'provinsi' => $this->provinsi,
            'mitra_yayasan' => $this->mitra_yayasan,
            'telepon' => $this->telepon,
            'kapasitas_porsi_harian' => $this->kapasitas_porsi_harian,
            'status_operasional' => $this->status_operasional->value,
            'created_at' => $this->created_at?->toIso8601String(),
            'updated_at' => $this->updated_at?->toIso8601String(),
        ] + ($keuangan ? [
            'nama_ketua_yayasan' => $this->nama_ketua_yayasan,
        ] + ($rekening ? [
            'no_va' => $this->no_va,
            'saldo_awal' => $this->saldo_awal === null ? null : (int) $this->saldo_awal,
            'saldo_awal_tanggal' => $this->saldo_awal_tanggal?->toDateString(),
        ] : []) + [
            'pengaturan_anggaran' => $this->pengaturanAnggaran(),
            'pengaturan_anggaran_kustom' => [
                'acuan_bahan_baku_kecil' => $this->acuan_bahan_baku_kecil,
                'acuan_bahan_baku_lainnya' => $this->acuan_bahan_baku_lainnya,
                'insentif_fasilitas_per_hari' => $this->insentif_fasilitas_per_hari,
                'insentif_fasilitas_maks_hari_minggu' => $this->insentif_fasilitas_maks_hari_minggu,
            ],
            'izin' => PetaHak::izin($user, $this->resource, ['ubah_saldo_awal' => 'ubahSaldoAwal']),
        ] : []);
    }
}
