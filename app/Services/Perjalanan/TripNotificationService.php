<?php

namespace App\Services\Perjalanan;

use App\Enums\Role;
use App\Enums\StatusJadwalDistribusi;
use App\Enums\StatusKirim;
use App\Enums\StatusPerjalanan;
use App\Events\DistribusiDiterima;
use App\Events\PerjalananDimulai;
use App\Events\PerjalananTerlambat;
use App\Events\PerjalananTiba;
use App\Models\JadwalDistribusi;
use App\Models\NotifikasiPerjalanan;
use App\Models\Scopes\SppgScope;
use App\Models\TitikLayanan;
use App\Models\User;
use App\Services\Notification\StatusKirimPic;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Logika bisnis Notifikasi Perjalanan Mobil (FR-12).
 *
 * Estimasi tiba (zona waktu config('operasional.timezone') = Asia/Jakarta):
 *   1. manual   : estimasi_menit dari input pengguna;
 *   2. jarak    : ceil(jarak_km / kecepatan_rata_rata_kmj * 60) + buffer_menit (jarak_km > 0);
 *   3. jadwal   : jam_rencana_tiba - jam_berangkat pada jadwal distribusi (bila positif);
 *   4. default  : durasi_default_menit.
 *   Sumber 2-4 dibatasi ke [durasi_minimum_menit, durasi_maksimum_menit].
 *   estimasi_tiba = waktu_berangkat + durasi_menit.
 *
 * Service ini hanya memancarkan event (PerjalananDimulai/Tiba/Terlambat/DistribusiDiterima); tidak mengirim pesan
 * (listener KirimNotifikasiDomain menjadwalkan job SendTelegramNotification di antrean).
 *
 * Dua jalur menuju "berangkat" disatukan (isu #177): memicu notifikasi perjalanan dari jadwal berstatus "siap" ikut
 * mengubah status jadwal menjadi "berangkat" (mulai()), dan PATCH status jadwal ke "berangkat" memakai service ini
 * (berangkatkanDariJadwal()) sehingga PIC mendapat pesan. Keduanya idempoten terhadap perjalanan aktif.
 */
class TripNotificationService
{
    public const SUMBER_MANUAL = 'manual';

    public const SUMBER_JARAK = 'jarak';

    public const SUMBER_JADWAL = 'jadwal';

    public const SUMBER_DEFAULT = 'default';

    public const PESAN_PETUGAS_LAIN = 'Jadwal distribusi ini ditugaskan kepada petugas lain.';

    public function __construct(private ?EstimasiPerjalanan $estimasi = null)
    {
        $this->estimasi ??= new EstimasiPerjalanan;
    }

    /**
     * Aturan penugasan pemicu (F-02): relawan hanya boleh memicu jadwal yang ditugaskan kepadanya atau yang belum
     * punya petugas; peran lain (Kepala SPPG, Admin, dst.) tidak dibatasi penugasan, hanya Policy create.
     */
    public static function bolehMemicu(User $pemicu, JadwalDistribusi $jadwal): bool
    {
        if ($pemicu->role !== Role::Relawan) {
            return true;
        }

        return $jadwal->petugas_id === null || (int) $jadwal->petugas_id === (int) $pemicu->getKey();
    }

    public function zona(): string
    {
        return $this->estimasi->zona();
    }

    public function sekarang(): Carbon
    {
        return $this->estimasi->sekarang();
    }

    /**
     * @return array{menit: int, tiba: Carbon, sumber: string}
     */
    public function hitungEstimasi(JadwalDistribusi $jadwal, TitikLayanan $titik, CarbonInterface $berangkat, ?int $manualMenit = null): array
    {
        return $this->estimasi->hitung($jadwal, $titik, $berangkat, $manualMenit);
    }

    /**
     * Pratinjau tanpa menyimpan (layar "Berangkat & Kirim Notifikasi").
     *
     * @return array{waktu_berangkat: Carbon, estimasi_tiba: Carbon, estimasi_menit: int, estimasi_sumber: string, penerima: string, pesan: string}
     */
    public function pratinjau(JadwalDistribusi $jadwal, ?CarbonInterface $berangkat = null, ?int $manualMenit = null): array
    {
        $this->pastikanBisaBerangkat($jadwal);
        $rencana = $this->estimasi->siapkanRencanaBerangkat($jadwal, $berangkat, $manualMenit);

        return [
            'waktu_berangkat' => $rencana['berangkat'],
            'estimasi_tiba' => $rencana['estimasi']['tiba'],
            'estimasi_menit' => $rencana['estimasi']['menit'],
            'estimasi_sumber' => $rencana['estimasi']['sumber'],
            'penerima' => $rencana['pic'] ? 'pic' : 'kepala_sppg',
            'pesan' => $rencana['pesan'],
        ];
    }

    /**
     * Mulai perjalanan: catat notifikasi berstatus "berangkat" lalu pancarkan PerjalananDimulai.
     *
     * @param  (Closure(NotifikasiPerjalanan): void)|null  $setelahSimpan  dijalankan setelah baris disimpan dan SEBELUM event
     *                                                                     dipancarkan, di transaksi yang sama (mis. jejak audit Bot); galat di sini membatalkan
     *                                                                     seluruh perjalanan tanpa event/notifikasi. REST tidak memakainya.
     */
    public function mulai(User $pemicu, JadwalDistribusi $jadwal, ?CarbonInterface $berangkat = null, ?int $manualMenit = null, ?Closure $setelahSimpan = null): NotifikasiPerjalanan
    {
        return DB::transaction(function () use ($pemicu, $jadwal, $berangkat, $manualMenit, $setelahSimpan) {
            // Kunci baris jadwal agar dua pemicu bersamaan tidak membuat perjalanan ganda.
            $jadwal = JadwalDistribusi::query()->whereKey($jadwal->getKey())->lockForUpdate()->firstOrFail();
            // Jaring pengaman jalur non-REST (bot/AI): penugasan diperiksa pada baris yang sudah dikunci.
            if (! self::bolehMemicu($pemicu, $jadwal)) {
                throw ValidationException::withMessages(['jadwal_distribusi_id' => [self::PESAN_PETUGAS_LAIN]]);
            }
            $this->pastikanBisaBerangkat($jadwal);

            $rencana = $this->estimasi->siapkanRencanaBerangkat($jadwal, $berangkat, $manualMenit);
            $notifikasi = $this->simpanNotifikasiBerangkat($pemicu, $jadwal, $rencana);

            // Satu transaksi: memicu dari jadwal "siap" ikut membuat jadwal "berangkat" (tanpa pesan kedua).
            if ($jadwal->status === StatusJadwalDistribusi::Siap) {
                $jadwal->status = StatusJadwalDistribusi::Berangkat;
                $jadwal->save();
            }

            if ($setelahSimpan !== null) {
                $setelahSimpan($notifikasi);
            }

            event(PerjalananDimulai::dari($notifikasi));

            return $notifikasi;
        });
    }

    /**
     * Jalur PATCH status jadwal distribusi ke "berangkat" (dipanggil DistributionScheduleService setelah gerbang mutu
     * dan transisi divalidasi). Aturan petugas F-02 berlaku (pelanggaran -> 422 pada field status). Idempoten: bila sudah ada perjalanan
     * aktif untuk jadwal ini, hanya status jadwal yang diselaraskan dan TIDAK ada perjalanan/pesan baru (mengembalikan null).
     * Selain itu memanggil mulai() sehingga estimasi tiba dihitung dan PIC (atau Kepala SPPG bila PIC belum terhubung)
     * dijadwalkan menerima pesan lewat antrean.
     *
     * @throws ValidationException
     */
    public function berangkatkanDariJadwal(User $pemicu, JadwalDistribusi $jadwal): ?NotifikasiPerjalanan
    {
        return DB::transaction(function () use ($pemicu, $jadwal) {
            $kunci = JadwalDistribusi::query()->whereKey($jadwal->getKey())->lockForUpdate()->firstOrFail();

            if (! self::bolehMemicu($pemicu, $kunci)) {
                throw ValidationException::withMessages(['status' => [self::PESAN_PETUGAS_LAIN]]);
            }

            $adaAktif = NotifikasiPerjalanan::query()->where('jadwal_distribusi_id', $kunci->id)->aktif()->exists();

            if ($adaAktif) {
                if ($kunci->status === StatusJadwalDistribusi::Siap) {
                    $kunci->status = StatusJadwalDistribusi::Berangkat;
                    $kunci->save();
                }

                return null;
            }

            return $this->mulai($pemicu, $kunci);
        });
    }

    /**
     * Pesan konfirmasi "diterima" ke PIC titik layanan (atau Kepala SPPG bila PIC belum terhubung Telegram). Dipanggil
     * setelah status jadwal menjadi "diterima" di transaksi yang sama. Sekali per jadwal (penanda
     * jadwal_distribusis.notif_diterima_status diatur atomik): tidak ada pesan ganda bila status/bukti diulang.
     * Status kirim awal: menunggu (PIC terhubung) atau dialihkan_ke_kepala; hasil kirim diperbarui DeliveryTracker.
     */
    public function konfirmasiDiterima(JadwalDistribusi $jadwal, ?CarbonInterface $waktuTerima = null): void
    {
        $jadwal->loadMissing('titikLayanan');
        $titik = $jadwal->titikLayanan;

        if ($titik === null) {
            return;
        }

        $waktuTerima = $this->estimasi->normalisasiWaktu($waktuTerima);
        $status = $titik->picTerhubung() ? StatusKirimPic::MENUNGGU : StatusKirimPic::DIALIHKAN_KE_KEPALA;
        $nilai = ['notif_diterima_status' => $status, 'notif_diterima_waktu' => $waktuTerima->toDateTimeString()];

        $diperbarui = JadwalDistribusi::query()->withoutGlobalScopes()->whereKey($jadwal->getKey())
            ->whereNull('notif_diterima_status')->update($nilai);

        if ($diperbarui !== 1) {
            return;
        }

        $jadwal->forceFill($nilai)->syncOriginalAttributes(array_keys($nilai));

        event(DistribusiDiterima::dari($jadwal, $waktuTerima));
    }

    /**
     * Ubah status sesuai transisi valid. Tiba memancarkan PerjalananTiba.
     */
    public function ubahStatus(NotifikasiPerjalanan $notifikasi, StatusPerjalanan $tujuan, ?string $alasan = null): NotifikasiPerjalanan
    {
        return DB::transaction(function () use ($notifikasi, $tujuan, $alasan) {
            $notifikasi = NotifikasiPerjalanan::query()->whereKey($notifikasi->getKey())->lockForUpdate()->firstOrFail();
            $asal = $notifikasi->status_perjalanan;

            if (! $asal->bolehKe($tujuan)) {
                throw ValidationException::withMessages([
                    'status' => ["Status perjalanan tidak dapat diubah dari {$asal->label()} ke {$tujuan->label()}."],
                ]);
            }

            $this->terapkanPerubahanStatus($notifikasi, $tujuan, $alasan);

            if ($tujuan === StatusPerjalanan::Tiba) {
                event(PerjalananTiba::dari($notifikasi));
            }

            return $notifikasi;
        });
    }

    /**
     * Tandai perjalanan aktif yang estimasinya terlewati. Sekali per perjalanan (penanda
     * terlambat_dideteksi_pada di-set atomik sehingga pemindai paralel tidak menggandakan event).
     *
     * @return int jumlah perjalanan yang baru ditandai terlambat
     */
    public function deteksiKeterlambatan(?CarbonInterface $sekarang = null): int
    {
        $sekarang = $this->estimasi->normalisasiWaktu($sekarang);
        $jumlah = 0;

        $ids = NotifikasiPerjalanan::query()->withoutGlobalScope(SppgScope::class)
            ->aktif()
            ->whereNull('terlambat_dideteksi_pada')
            ->where('estimasi_tiba', '<', $sekarang)
            ->orderBy('id')
            ->pluck('id');

        foreach ($ids as $id) {
            $diperbarui = NotifikasiPerjalanan::query()->withoutGlobalScope(SppgScope::class)
                ->whereKey($id)
                ->aktif()
                ->whereNull('terlambat_dideteksi_pada')
                ->update(['terlambat_dideteksi_pada' => $sekarang]);

            if ($diperbarui !== 1) {
                continue;
            }

            $notifikasi = NotifikasiPerjalanan::query()->withoutGlobalScope(SppgScope::class)->with('titikLayanan')->find($id);

            if ($notifikasi !== null) {
                event(PerjalananTerlambat::dari($notifikasi));
                $jumlah++;
            }
        }

        return $jumlah;
    }

    /** @throws ValidationException */
    public function pastikanBisaBerangkat(JadwalDistribusi $jadwal): void
    {
        $galat = fn (string $pesan) => ValidationException::withMessages(['jadwal_distribusi_id' => [$pesan]]);

        if (! in_array($jadwal->status, [StatusJadwalDistribusi::Siap, StatusJadwalDistribusi::Berangkat], true)) {
            throw $galat('Jadwal distribusi harus berstatus siap berangkat.');
        }

        if ($jadwal->titikLayanan === null) {
            throw $galat('Titik layanan tujuan jadwal distribusi tidak ditemukan.');
        }

        if ($jadwal->jadwalProduksi === null || ! $jadwal->jadwalProduksi->isLayakDistribusi()) {
            throw $galat('Hasil pemeriksaan mutu batch produksi belum Layak, keberangkatan ditolak.');
        }

        $adaAktif = NotifikasiPerjalanan::query()->where('jadwal_distribusi_id', $jadwal->id)->aktif()->exists();

        if ($adaAktif) {
            throw $galat('Sudah ada perjalanan aktif untuk jadwal distribusi ini.');
        }
    }

    /**
     * @param  array{titik: TitikLayanan, berangkat: Carbon, estimasi: array{menit: int, tiba: Carbon, sumber: string}, pic: bool, pesan: string}  $rencana
     */
    private function simpanNotifikasiBerangkat(User $pemicu, JadwalDistribusi $jadwal, array $rencana): NotifikasiPerjalanan
    {
        $titik = $rencana['titik'];
        $pic = $rencana['pic'];
        $estimasi = $rencana['estimasi'];

        $notifikasi = new NotifikasiPerjalanan;
        $notifikasi->forceFill(['sppg_id' => $jadwal->sppg_id]);
        $notifikasi->fill([
            'jadwal_distribusi_id' => $jadwal->id,
            'titik_layanan_id' => $titik->id,
            'dipicu_oleh' => $pemicu->getKey(),
            'penerima_chat_id' => $pic ? $titik->pic_telegram_chat_id : null,
            'dialihkan_ke_kepala' => ! $pic,
            // FR-12: PIC belum terhubung -> dialihkan ke Kepala SPPG dan dicatat "tidak terkirim".
            'status_kirim' => $pic ? StatusKirim::Menunggu : StatusKirim::TidakTerkirim,
            'status_perjalanan' => StatusPerjalanan::Berangkat,
            'waktu_berangkat' => $rencana['berangkat'],
            'estimasi_tiba' => $estimasi['tiba'],
            'estimasi_menit' => $estimasi['menit'],
            'estimasi_sumber' => $estimasi['sumber'],
            'pesan' => $rencana['pesan'],
        ]);
        $notifikasi->save();

        return $notifikasi;
    }

    private function terapkanPerubahanStatus(NotifikasiPerjalanan $notifikasi, StatusPerjalanan $tujuan, ?string $alasan): void
    {
        $alasan = $alasan === null ? null : trim($alasan);

        if ($tujuan === StatusPerjalanan::Dibatalkan && ($alasan === null || $alasan === '')) {
            throw ValidationException::withMessages(['alasan' => ['Alasan pembatalan wajib diisi.']]);
        }

        $notifikasi->status_perjalanan = $tujuan;

        if ($tujuan === StatusPerjalanan::Tiba) {
            $notifikasi->waktu_tiba = $this->sekarang();
        } elseif ($tujuan === StatusPerjalanan::Dibatalkan) {
            $notifikasi->waktu_dibatalkan = $this->sekarang();
            $notifikasi->alasan_batal = $alasan;
        }

        $notifikasi->save();
    }
}
