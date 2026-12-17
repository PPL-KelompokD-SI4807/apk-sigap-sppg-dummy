<?php

namespace App\Services\Storage;

use App\Models\Lampiran;
use Illuminate\Contracts\Filesystem\Filesystem;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use InvalidArgumentException;

/**
 * Unggahan gambar aman (NFR-06) untuk semua modul (bukti distribusi, keuangan, keluhan, mutu, ...).
 *
 * Alur: siapkan() [validasi + bersihkan oleh PemeriksaGambarUnggahan, di luar transaksi] ->
 * simpan() [tulis disk privat + baris lampirans, di dalam transaksi modul]. Atau unggah() =
 * keduanya sekaligus.
 *
 * simpan(): jalur uploads/{sppg_id}/{modul}/{uuid}.{ext} (ekstensi dari hasil deteksi), sha256 dan
 * ukuran berkas TERSIMPAN dicatat. Bila transaksi pemanggil di-rollback, berkas dihapus lagi.
 *
 * Kegagalan validasi -> ValidationException (422) pada nama field yang diberikan pemanggil.
 */
class SecureUploadService
{
    private readonly PemeriksaGambarUnggahan $pemeriksa;

    private readonly IndukLampiran $indukLampiran;

    public function __construct(?PemrosesGambar $pemroses = null)
    {
        $this->pemeriksa = new PemeriksaGambarUnggahan($pemroses);
        $this->indukLampiran = new IndukLampiran;
    }

    /** True bila gambar di-encode ulang via GD (bukan mode ketat). */
    public static function modeEncodeUlang(): bool
    {
        return GdPemrosesGambar::tersedia();
    }

    /**
     * Validasi + bersihkan berkas. Panggil SEBELUM membuka transaksi (operasi CPU berat).
     *
     * @throws ValidationException
     */
    public function siapkan(UploadedFile $berkas, string $field = 'berkas'): GambarSiap
    {
        try {
            return $this->pemeriksa->periksa($berkas);
        } catch (BerkasDitolak $e) {
            throw ValidationException::withMessages([$field => [$e->getMessage()]]);
        }
    }

    /** Tulis gambar ke disk privat dan catat di lampirans (polimorfik ke pemilik tujuan). */
    public function simpan(GambarSiap $gambar, TujuanLampiran $tujuan): Lampiran
    {
        $tujuan->klasifikasi->pastikanValid();
        $pemilik = $tujuan->pemilik;
        $sppgId = (int) $pemilik->getAttribute('sppg_id');

        if ($sppgId < 1 || ! $pemilik->exists) {
            throw new InvalidArgumentException('Pemilik lampiran harus record ber-SPPG yang sudah tersimpan.');
        }

        return $this->tulis($gambar, $tujuan->atribut($gambar, $sppgId), true);
    }

    /**
     * Simpan unggahan "tertunda" (belum terikat ke record induk): klien lalu mengirim lampiran_ids
     * pada store/update modul (lihat PengikatLampiran). lampiranable_type/id NULL sampai terikat.
     */
    public function simpanTertunda(GambarSiap $gambar, TujuanLampiranTertunda $tujuan): Lampiran
    {
        $tujuan->klasifikasi->pastikanValid();

        if ($tujuan->sppgId < 1) {
            throw new InvalidArgumentException('SPPG unggahan tidak valid.');
        }

        return $this->tulis($gambar, $tujuan->atribut($gambar), false);
    }

    /**
     * Hapus semua lampiran milik $pemilik (baris + berkas). Di dalam transaksi, berkas baru dihapus
     * setelah commit (rollback -> berkas tetap ada). Mengembalikan jumlah baris yang dihapus.
     */
    public function hapusSemua(Model $pemilik): int
    {
        $query = Lampiran::query()->withoutGlobalScopes()
            ->where('lampiranable_type', $pemilik->getMorphClass())
            ->where('lampiranable_id', $pemilik->getKey());

        $paths = (clone $query)->pluck('path')->map(fn ($p) => (string) $p)->all();
        $jumlah = $query->delete();
        $hapus = function () use ($paths): void {
            foreach ($paths as $path) {
                $this->hapusBerkas($path);
            }
        };

        DB::transactionLevel() > 0 ? DB::afterCommit($hapus) : $hapus();

        return $jumlah;
    }

    /** siapkan() + simpan() sekaligus. */
    public function unggah(UploadedFile $berkas, TujuanLampiran $tujuan, string $field = 'berkas'): Lampiran
    {
        return $this->simpan($this->siapkan($berkas, $field), $tujuan);
    }

    /** Baca isi lampiran untuk disajikan (lihat PembacaLampiran). */
    public function baca(Lampiran $lampiran): ?string
    {
        return (new PembacaLampiran)->baca($lampiran);
    }

    /** Record induk lampiran (allowlist modul), atau null -> pemanggil memberi 404. */
    public function induk(Lampiran $lampiran): ?Model
    {
        return $this->indukLampiran->induk($lampiran);
    }

    /** Slug modul allowlist untuk kelas/morph type, atau null. */
    public function slugModul(string $tipe): ?string
    {
        return $this->indukLampiran->slugModul($tipe);
    }

    public function hapusBerkas(string $path): void
    {
        try {
            $this->disk()->delete($path);
        } catch (\Throwable) {
            // Berkas yatim dibersihkan manual; jangan gagalkan permintaan.
        }
    }

    /**
     * Tulis berkas lalu baris lampirans; kegagalan catat menghapus berkas lagi. $daftarRollback:
     * berkas ikut dihapus bila transaksi pemanggil di-rollback (jalur simpan terikat).
     *
     * @param  array<string, mixed>  $atribut  wajib memuat sppg_id + modul untuk jalur disk
     */
    private function tulis(GambarSiap $gambar, array $atribut, bool $daftarRollback): Lampiran
    {
        $path = sprintf('uploads/%d/%s/%s.%s', $atribut['sppg_id'], $atribut['modul'], (string) Str::uuid(), $gambar->ekstensi);
        $this->disk()->put($path, $gambar->isi);

        if ($daftarRollback && DB::transactionLevel() > 0) {
            DB::afterRollBack(fn () => $this->hapusBerkas($path));
        }

        try {
            $lampiran = new Lampiran;
            $lampiran->forceFill($atribut + ['path' => $path])->save();
        } catch (\Throwable $e) {
            $this->hapusBerkas($path);

            throw $e;
        }

        return $lampiran;
    }

    private function disk(): Filesystem
    {
        return Storage::disk((string) config('unggahan.disk', 'uploads'));
    }
}
