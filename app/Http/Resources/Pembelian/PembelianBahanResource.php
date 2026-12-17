<?php

namespace App\Http\Resources\Pembelian;

use App\Enums\StatusPembelianBahan;
use App\Http\Resources\Concerns\FormatsWib;
use App\Http\Resources\Concerns\KolomDasar;
use App\Http\Resources\LampiranResource;
use App\Models\PembelianBahan;
use App\Models\User;
use App\Support\PetaHak;
use Illuminate\Http\Request;
use Illuminate\Http\Resources\Json\JsonResource;

/**
 * Pembelian bahan. `total` rupiah bulat (int); `harga_referensi` hanya terisi pada detail (relasi
 * `hargaReferensi` dimuat controller) dan bersifat informatif. Jalur nota internal tidak dikirim.
 *
 * @mixin PembelianBahan
 */
class PembelianBahanResource extends JsonResource
{
    use FormatsWib, KolomDasar;

    /** @return array<string, mixed> */
    public function toArray(Request $request): array
    {
        /** @var PembelianBahan $p */
        $p = $this->resource;
        $lampirans = $p->relationLoaded('lampirans') ? $p->lampirans : $p->lampirans()->get();
        $harga = $p->relationLoaded('hargaReferensi') ? $p->getRelation('hargaReferensi') : null;

        $data = [
            ...$this->identitasSppg($p),
            'tanggal_beli' => $p->tanggal_beli?->toDateString(),
            'bahan_baku' => $p->bahanBaku === null ? null : ['id' => $p->bahanBaku->id, 'nama' => $p->bahanBaku->nama, 'satuan' => $p->bahanBaku->satuan],
            'pemasok' => $this->referensiNama($p->pemasok),
            'jumlah' => (float) $p->jumlah,
            'satuan' => $p->satuan,
            'harga_satuan' => (float) $p->harga_satuan,
            'total' => (int) round((float) $p->getRawOriginal('total')),
            'catatan' => $p->catatan,
            ...$this->statusPembelian($p),
            'dicatat_oleh' => $this->referensiPengguna($p->pencatat),
            'diverifikasi_oleh' => $this->referensiPengguna($p->pemverifikasi),
            'diverifikasi_pada' => $this->wib($p->diverifikasi_pada),
            'lampirans' => LampiranResource::collection($lampirans),
            'izin' => $this->izin($request->user(), $p),
            ...$this->capWaktuWib($p),
        ];

        if ($p->relationLoaded('hargaReferensi')) {
            $data['harga_referensi'] = $this->hargaReferensi($p, $harga);
        }

        return $data;
    }

    /**
     * Izin per record = Policy yang sama dengan endpoint. `ubah` dan `verifikasi` juga mensyaratkan keadaan yang
     * ditegakkan service (terverifikasi bersifat final -> tidak dapat diubah; verifikasi hanya saat `diajukan`).
     *
     * @return array<string, bool>
     */
    private function izin(?User $user, PembelianBahan $p): array
    {
        $izin = PetaHak::izin($user, $p, ['ubah' => 'update', 'hapus' => 'delete', 'lampirkan' => 'lampirkan', 'verifikasi' => 'verifikasi']);
        $izin['ubah'] = $izin['ubah'] && $p->status->bisaDiubah();
        $izin['verifikasi'] = $izin['verifikasi'] && $p->status === StatusPembelianBahan::Diajukan;

        return $izin;
    }

    /** @return array<string, mixed>|null */
    private function hargaReferensi(PembelianBahan $p, mixed $harga): ?array
    {
        return $harga === null ? null : [
            'harga' => (float) $harga->harga,
            'berlaku_mulai' => $harga->berlaku_mulai?->toDateString(),
            'selisih_persen' => (float) $p->harga_satuan > 0 && (float) $harga->harga > 0
                ? round(((float) $p->harga_satuan - (float) $harga->harga) / (float) $harga->harga * 100, 2)
                : null,
        ];
    }

    /** @return array<string, mixed> */
    private function statusPembelian(PembelianBahan $p): array
    {
        return [
            'status' => $p->status->value,
            'status_label' => $p->status->label(),
            'versi' => (int) $p->versi,
            'alasan_penolakan' => $p->alasan_penolakan,
            'pengeluaran_id' => $p->pengeluaran_id,
        ];
    }
}
