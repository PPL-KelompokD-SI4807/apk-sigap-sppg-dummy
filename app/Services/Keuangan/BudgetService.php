<?php

namespace App\Services\Keuangan;

use App\Enums\StatusPersetujuanPengeluaran;
use App\Models\PencairanDana;
use App\Models\Pengeluaran;
use App\Models\User;
use App\Services\Auth\GalatAuth;
use App\Services\Persetujuan\PersetujuanPengeluaranService;
use App\Services\Storage\GambarSiap;
use App\Services\Storage\KlasifikasiLampiran;
use App\Services\Storage\SecureUploadService;
use App\Services\Storage\TujuanLampiran;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Carbon;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Anggaran per periode (PBI 14, FR-09, FR-10). Semua nominal = rupiah bulat (int), tanpa float.
 * Agregasi ringkasan ada di RingkasanAnggaran; event ambang 80%/100% di AmbangAnggaran.
 *
 * Keputusan FR-09: pengeluaran yang melebihi sisa anggaran TETAP DICATAT (data berasal dari
 * dokumen sumber; proposal meminta peringatan 80%/100%, bukan blokir) dan ditandai
 * melebihi_anggaran=true. config('operasional.keuangan.tolak_melebihi_anggaran')=true -> 422.
 *
 * Atomik: setiap tulis keuangan mengunci baris sppgs (lockForUpdate) sebagai mutex per SPPG,
 * lalu menghitung ulang dan mengevaluasi ambang di transaksi yang sama.
 */
class BudgetService
{
    public const MODUL_PENCAIRAN = 'keuangan-pencairan';

    public const MODUL_PENGELUARAN = 'keuangan-pengeluaran';

    public const ALASAN_VERSI = 'versi_tidak_cocok';

    public const ALASAN_DARI_PEMBELIAN = 'pengeluaran_dari_pembelian';

    public const POLA_PERIODE = RingkasanAnggaran::POLA_PERIODE;

    private readonly RingkasanAnggaran $ringkasanAnggaran;

    private readonly AmbangAnggaran $ambang;

    private readonly PemeriksaPerubahanPengeluaran $pemeriksaPerubahan;

    public function __construct(private readonly SecureUploadService $unggahan)
    {
        $this->ringkasanAnggaran = new RingkasanAnggaran;
        $this->ambang = new AmbangAnggaran;
        $this->pemeriksaPerubahan = new PemeriksaPerubahanPengeluaran;
    }

    public function periodeDari(CarbonInterface|string $tanggal): string
    {
        return ($tanggal instanceof CarbonInterface ? Carbon::instance($tanggal) : Carbon::parse($tanggal, $this->ringkasanAnggaran->zona()))->format('Y-m');
    }

    public function periodeBerjalan(): string
    {
        return Carbon::now($this->ringkasanAnggaran->zona())->format('Y-m');
    }

    /** @return array<string, mixed> lihat RingkasanAnggaran::ringkasan() */
    public function ringkasan(int $sppgId, string $periode): array
    {
        return $this->ringkasanAnggaran->ringkasan($sppgId, $periode);
    }

    /** @param array<string, mixed> $data hasil validasi StorePencairanDanaRequest */
    public function catatPencairan(KonteksPencatatanKeuangan $konteks, array $data, ?GambarSiap $bukti = null): PencairanDana
    {
        return DB::transaction(function () use ($konteks, $data, $bukti) {
            $this->kunciSppg($konteks->sppgId);

            $pencairan = $this->pencairanBaru($konteks, $data);
            $pencairan->save();

            $this->lampirkan($pencairan, $bukti, new TujuanLampiranKeuangan(new KlasifikasiLampiran(self::MODUL_PENCAIRAN, 'bukti'), 'bukti_path', $konteks->pengguna));
            $this->evaluasiAmbang($konteks->sppgId, $pencairan->periode, true);

            return $pencairan;
        });
    }

    public function ubahPencairan(User $pengguna, PencairanDana $pencairan, PerubahanPencairan $perubahan): PencairanDana
    {
        return DB::transaction(function () use ($pengguna, $pencairan, $perubahan) {
            $sppgId = (int) $pencairan->sppg_id;
            $this->kunciSppg($sppgId);
            $pencairan = $this->kunciBaris(PencairanDana::class, (int) $pencairan->getKey());
            $periodeLama = $pencairan->periode;
            $data = $perubahan->data;

            $pencairan->fill(array_intersect_key($data, array_flip(['periode', 'sumber_dana', 'tanggal_cair', 'no_referensi', 'catatan'])));

            if (array_key_exists('nominal', $data)) {
                $pencairan->nominal = (int) $data['nominal'];
            }

            $pencairan->save();
            $this->lampirkan($pencairan, $perubahan->bukti, new TujuanLampiranKeuangan(new KlasifikasiLampiran(self::MODUL_PENCAIRAN, 'bukti'), 'bukti_path', $pengguna));

            foreach (array_unique([$periodeLama, $pencairan->periode]) as $periode) {
                $this->evaluasiAmbang($sppgId, $periode, true);
            }

            return $pencairan;
        });
    }

    public function hapusPencairan(PencairanDana $pencairan): void
    {
        DB::transaction(function () use ($pencairan) {
            $sppgId = (int) $pencairan->sppg_id;
            $this->kunciSppg($sppgId);
            $pencairan = $this->kunciBaris(PencairanDana::class, (int) $pencairan->getKey());
            $pencairan->delete();
            $this->evaluasiAmbang($sppgId, $pencairan->periode, true);
        });
    }

    /**
     * Catat pengeluaran langsung akuntan. `nominal >= ambang` -> `diajukan` + pengajuan ke investor;
     * di bawah ambang (hanya bila ambang > 0) -> langsung `disetujui` (cek sisa + ambang 80/100% saat itu).
     *
     * @param  array<string, mixed>  $data  hasil validasi StorePengeluaranRequest
     */
    public function catatPengeluaran(KonteksPencatatanKeuangan $konteks, array $data, ?GambarSiap $nota = null): Pengeluaran
    {
        return DB::transaction(function () use ($konteks, $data, $nota) {
            $this->kunciSppg($konteks->sppgId);
            $nominal = (int) $data['nominal'];

            $pengeluaran = new Pengeluaran;
            $pengeluaran->forceFill([
                'sppg_id' => $konteks->sppgId,
                'status_persetujuan' => StatusPersetujuanPengeluaran::Diajukan,
                'versi' => 1,
            ]);
            $pengeluaran->fill(array_intersect_key($data, array_flip(['pencairan_dana_id', 'pemasok_id', 'tanggal', 'kategori', 'sub_kategori', 'uraian'])) + [
                'dicatat_oleh' => $konteks->pengguna->getKey(),
                'nominal' => $nominal,
                'melebihi_anggaran' => false,
            ]);
            $pengeluaran->save();

            $this->lampirkan($pengeluaran, $nota, new TujuanLampiranKeuangan(new KlasifikasiLampiran(self::MODUL_PENGELUARAN, 'nota'), 'nota_path', $konteks->pengguna));
            $this->ajukanAtauSetujui($konteks->pengguna, $pengeluaran, $nominal);

            return $pengeluaran;
        });
    }

    /**
     * Ubah pengeluaran (kunci optimistik `versi`). Perubahan apa pun menaikkan versi, mengembalikan status ke
     * `diajukan` (pengajuan lama yang masih menunggu dibatalkan, pengajuan baru dibuat). Pengeluaran hasil
     * verifikasi pembelian tidak dapat diubah lewat sini.
     *
     * Pengecualian (ADR 2026-11-18): bila pengeluaran sudah `disetujui` dan satu-satunya atribut yang benar-benar
     * berubah adalah `sub_kategori` (klasifikasi pelaporan; field lain bernilai sama dianggap tidak berubah, tanpa
     * nota baru), status TETAP `disetujui`, tanpa pengajuan ulang dan tanpa notifikasi investor. Versi tetap naik
     * (kunci optimistik) dan perubahan tercatat di audit_logs (event `updated`: user, waktu, sub_kategori lama/baru).
     */
    public function ubahPengeluaran(User $pengguna, Pengeluaran $pengeluaran, PerubahanPengeluaran $perubahan): Pengeluaran
    {
        return DB::transaction(function () use ($pengguna, $pengeluaran, $perubahan) {
            $this->kunciSppg((int) $pengeluaran->sppg_id);
            $pengeluaran = $this->kunciBaris(Pengeluaran::class, (int) $pengeluaran->getKey());
            $this->pastikanBisaDiubah($pengeluaran, $perubahan->versi);
            $data = $perubahan->data;

            $pengeluaran->fill(array_intersect_key($data, array_flip(['pencairan_dana_id', 'pemasok_id', 'tanggal', 'kategori', 'sub_kategori', 'uraian'])));

            if (array_key_exists('nominal', $data)) {
                $pengeluaran->nominal = (int) $data['nominal'];
            }

            if ($perubahan->nota === null && $this->pemeriksaPerubahan->hanyaSubKategoriBerubah($pengeluaran)) {
                $pengeluaran->forceFill(['versi' => (int) $pengeluaran->versi + 1])->save();

                return $pengeluaran;
            }

            return $this->finalisasiUbahPengeluaran($pengguna, $pengeluaran, $perubahan->nota);
        });
    }

    public function hapusPengeluaran(Pengeluaran $pengeluaran): void
    {
        DB::transaction(function () use ($pengeluaran) {
            $this->kunciSppg((int) $pengeluaran->sppg_id);
            $kunci = $this->kunciBaris(Pengeluaran::class, (int) $pengeluaran->getKey());

            if ($kunci->pembelian_bahan_id !== null) {
                throw GalatAuth::respons(GalatAuth::inti(409, self::ALASAN_DARI_PEMBELIAN, 'Pengeluaran ini berasal dari pembelian bahan terverifikasi dan tidak dapat dihapus.'));
            }

            app(PersetujuanPengeluaranService::class)->batalkanMenunggu($kunci, PersetujuanPengeluaranService::CATATAN_DIHAPUS);
            $kunci->delete();
        });
    }

    /**
     * Setujui pengeluaran (keputusan investor, verifikasi pembelian, atau di bawah ambang): hitung
     * `melebihi_anggaran` terhadap sisa anggaran (hanya pengeluaran disetujui lain) lalu evaluasi ambang
     * 80/100%. Pemanggil WAJIB sudah mengunci sppgs + baris pengeluaran di transaksi yang sama, dan status
     * tersimpan pengeluaran belum `disetujui`.
     */
    public function setujuiPengeluaran(Pengeluaran $pengeluaran): void
    {
        $sppgId = (int) $pengeluaran->sppg_id;
        $periode = $this->periodeDari($pengeluaran->tanggal);
        $nominal = $this->rupiah($pengeluaran->getAttributes()['nominal']);
        $r = $this->ringkasan($sppgId, $periode);
        $melebihi = $this->cekSisa($nominal, $r['anggaran'] - $r['terpakai']);

        $pengeluaran->forceFill([
            'status_persetujuan' => StatusPersetujuanPengeluaran::Disetujui,
            'melebihi_anggaran' => $melebihi,
        ])->save();

        $this->evaluasiAmbang($sppgId, $periode, false);
    }

    /** True bila pengeluaran bernominal ini wajib disetujui investor (nominal >= ambang; ambang 0 = semua). */
    public function perluPersetujuan(int $nominal): bool
    {
        return $nominal >= max(0, (int) config('operasional.keuangan.ambang_persetujuan_pengeluaran', 0));
    }

    /**
     * Pancarkan event ambang yang baru terlewati (sekali per periode). $persenjataiUlang: hapus
     * penanda yang kondisinya tidak lagi terpenuhi (hanya saat anggaran berubah).
     */
    public function evaluasiAmbang(int $sppgId, string $periode, bool $persenjataiUlang): void
    {
        $this->ambang->evaluasi(new KonteksAmbang($sppgId, $periode, $persenjataiUlang), $this->ringkasan($sppgId, $periode));
    }

    /** Rupiah bulat dari nilai DB (string "150000.00", int, atau float SQLite) tanpa aritmetika float. */
    public function rupiah(mixed $nilai): int
    {
        return Rupiah::bulat($nilai);
    }

    public function persen(int $terpakai, int $anggaran): ?float
    {
        return $this->ringkasanAnggaran->persen($terpakai, $anggaran);
    }

    public function status(int $terpakai, int $anggaran): string
    {
        return $this->ringkasanAnggaran->status($terpakai, $anggaran);
    }

    /** Mutex per SPPG (urutan kunci pertama untuk semua tulis keuangan). */
    public function kunciSppg(int $sppgId): void
    {
        DB::table('sppgs')->where('id', $sppgId)->lockForUpdate()->first(['id']);
    }

    /** @param array<string, mixed> $data */
    private function pencairanBaru(KonteksPencatatanKeuangan $konteks, array $data): PencairanDana
    {
        $pencairan = new PencairanDana;
        $pencairan->forceFill(['sppg_id' => $konteks->sppgId]);
        $pencairan->fill(array_intersect_key($data, array_flip(['periode', 'sumber_dana', 'tanggal_cair', 'no_referensi', 'catatan'])) + [
            'dicatat_oleh' => $konteks->pengguna->getKey(),
            'nominal' => (int) $data['nominal'],
        ]);

        return $pencairan;
    }

    /** Jalur ubah pengeluaran biasa: status kembali diajukan, pengajuan lama dibatalkan, diajukan ulang. */
    private function finalisasiUbahPengeluaran(User $pengguna, Pengeluaran $pengeluaran, ?GambarSiap $nota): Pengeluaran
    {
        $pengeluaran->forceFill([
            'versi' => (int) $pengeluaran->versi + 1,
            'status_persetujuan' => StatusPersetujuanPengeluaran::Diajukan,
            'melebihi_anggaran' => false,
        ]);
        $pengeluaran->save();

        app(PersetujuanPengeluaranService::class)->batalkanMenunggu($pengeluaran, PersetujuanPengeluaranService::CATATAN_DIUBAH);
        $this->lampirkan($pengeluaran, $nota, new TujuanLampiranKeuangan(new KlasifikasiLampiran(self::MODUL_PENGELUARAN, 'nota'), 'nota_path', $pengguna));
        $this->ajukanAtauSetujui($pengguna, $pengeluaran, $this->rupiah($pengeluaran->getAttributes()['nominal']));

        return $pengeluaran;
    }

    private function ajukanAtauSetujui(User $pengaju, Pengeluaran $pengeluaran, int $nominal): void
    {
        if ($this->perluPersetujuan($nominal)) {
            app(PersetujuanPengeluaranService::class)->ajukan($pengaju, $pengeluaran, $nominal);

            return;
        }

        $this->setujuiPengeluaran($pengeluaran);
    }

    private function pastikanBisaDiubah(Pengeluaran $pengeluaran, int $versi): void
    {
        if ($pengeluaran->pembelian_bahan_id !== null) {
            throw GalatAuth::respons(GalatAuth::inti(409, self::ALASAN_DARI_PEMBELIAN, 'Pengeluaran ini berasal dari pembelian bahan terverifikasi dan tidak dapat diubah.'));
        }

        if ((int) $pengeluaran->versi !== $versi) {
            throw GalatAuth::respons(GalatAuth::inti(409, self::ALASAN_VERSI, 'Pengeluaran sudah berubah. Muat ulang lalu ubah kembali.'), GalatAuth::detail(tambahan: ['versi_server' => (int) $pengeluaran->versi]));
        }
    }

    /** True bila melebihi sisa; lempar 422 bila konfigurasi menolak. */
    private function cekSisa(int $nominal, int $sisa): bool
    {
        $melebihi = $nominal > $sisa;

        if ($melebihi && (bool) config('operasional.keuangan.tolak_melebihi_anggaran', false)) {
            throw ValidationException::withMessages([
                'nominal' => [sprintf('Nominal melebihi sisa anggaran periode (sisa Rp%s).', number_format(max(0, $sisa), 0, ',', '.'))],
            ]);
        }

        return $melebihi;
    }

    /**
     * Kunci baris model keuangan untuk diubah/dihapus di transaksi berjalan.
     *
     * @template T of Model
     *
     * @param  class-string<T>  $kelas
     * @return T
     */
    private function kunciBaris(string $kelas, int $id): Model
    {
        return $kelas::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }

    private function lampirkan(PencairanDana|Pengeluaran $model, ?GambarSiap $gambar, TujuanLampiranKeuangan $tujuan): void
    {
        if ($gambar === null) {
            return;
        }

        $lampiran = $this->unggahan->simpan($gambar, new TujuanLampiran($model, $tujuan->klasifikasi, $tujuan->pengunggah));
        $model->{$tujuan->kolom} = $lampiran->path;
        $model->save();
    }
}
