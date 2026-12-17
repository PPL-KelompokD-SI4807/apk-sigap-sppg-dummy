<?php

namespace App\Services\Perjalanan;

use App\Enums\Role;
use App\Enums\StatusJadwalDistribusi;
use App\Enums\StatusPerjalanan;
use App\Events\DistribusiDiterima;
use App\Events\PerjalananDimulai;
use App\Models\JadwalDistribusi;
use App\Models\NotifikasiPerjalanan;
use App\Models\TitikLayanan;
use App\Models\User;
use App\Services\Notification\StatusKirimPic;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Logika bisnis Notifikasi Perjalanan Mobil (FR-12). Estimasi tiba dihitung
 * PenghitungEstimasiPerjalanan; pencatatan baris oleh PencatatPerjalanan; transisi status oleh
 * PengubahStatusPerjalanan; deteksi keterlambatan oleh DetektorKeterlambatanPerjalanan.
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
    public const SUMBER_MANUAL = EstimasiTiba::SUMBER_MANUAL;

    public const SUMBER_JARAK = EstimasiTiba::SUMBER_JARAK;

    public const SUMBER_JADWAL = EstimasiTiba::SUMBER_JADWAL;

    public const SUMBER_DEFAULT = EstimasiTiba::SUMBER_DEFAULT;

    public const PESAN_PETUGAS_LAIN = 'Jadwal distribusi ini ditugaskan kepada petugas lain.';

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
        return (string) config('operasional.timezone', 'Asia/Jakarta');
    }

    public function sekarang(): Carbon
    {
        return Carbon::now($this->zona());
    }

    /**
     * @return array{menit: int, tiba: Carbon, sumber: string}
     */
    public function hitungEstimasi(JadwalDistribusi $jadwal, TitikLayanan $titik, MasukanEstimasi $masukan): array
    {
        return (new PenghitungEstimasiPerjalanan($this->zona()))->hitung($jadwal, $titik, $masukan)->keArray();
    }

    /**
     * Pratinjau tanpa menyimpan (layar "Berangkat & Kirim Notifikasi").
     *
     * @return array{waktu_berangkat: Carbon, estimasi_tiba: Carbon, estimasi_menit: int, estimasi_sumber: string, penerima: string, pesan: string}
     */
    public function pratinjau(JadwalDistribusi $jadwal, ?OpsiBerangkat $opsi = null): array
    {
        $this->pastikanBisaBerangkat($jadwal);
        $penghitung = new PenghitungEstimasiPerjalanan($this->zona());
        $rencana = (new PencatatPerjalanan($penghitung, $this->zona()))->rencana($jadwal, $opsi ?? new OpsiBerangkat);

        return [
            'waktu_berangkat' => $rencana->berangkat,
            ...$this->ringkasanEstimasi($rencana->estimasi),
            'penerima' => $rencana->titik->picTerhubung() ? 'pic' : 'kepala_sppg',
            'pesan' => $penghitung->susunPesan($jadwal, $rencana->titik, $rencana),
        ];
    }

    /** Mulai perjalanan: catat notifikasi berstatus "berangkat" lalu pancarkan PerjalananDimulai. */
    public function mulai(User $pemicu, JadwalDistribusi $jadwal, ?OpsiBerangkat $opsi = null): NotifikasiPerjalanan
    {
        $opsi ??= new OpsiBerangkat;

        return DB::transaction(function () use ($pemicu, $jadwal, $opsi) {
            // Kunci baris jadwal agar dua pemicu bersamaan tidak membuat perjalanan ganda.
            $jadwal = $this->kunciJadwal((int) $jadwal->getKey());
            // Jaring pengaman jalur non-REST (bot/AI): penugasan diperiksa pada baris yang sudah dikunci.
            if (! self::bolehMemicu($pemicu, $jadwal)) {
                throw ValidationException::withMessages(['jadwal_distribusi_id' => [self::PESAN_PETUGAS_LAIN]]);
            }
            $this->pastikanBisaBerangkat($jadwal);

            $notifikasi = (new PencatatPerjalanan(new PenghitungEstimasiPerjalanan($this->zona()), $this->zona()))->catat($pemicu, $jadwal, $opsi);

            if ($opsi->setelahSimpan !== null) {
                ($opsi->setelahSimpan)($notifikasi);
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
            $kunci = $this->kunciJadwal((int) $jadwal->getKey());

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

        $waktuTerima = $waktuTerima !== null ? Carbon::instance($waktuTerima)->setTimezone($this->zona()) : $this->sekarang();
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

    /** Ubah status sesuai transisi valid. Tiba memancarkan PerjalananTiba. */
    public function ubahStatus(NotifikasiPerjalanan $notifikasi, StatusPerjalanan $tujuan, ?string $alasan = null): NotifikasiPerjalanan
    {
        return (new PengubahStatusPerjalanan($this->zona()))->ubah($notifikasi, $tujuan, $alasan);
    }

    /**
     * Tandai perjalanan aktif yang estimasinya terlewati (sekali per perjalanan).
     *
     * @return int jumlah perjalanan yang baru ditandai terlambat
     */
    public function deteksiKeterlambatan(?CarbonInterface $sekarang = null): int
    {
        $sekarang = $sekarang !== null ? Carbon::instance($sekarang)->setTimezone($this->zona()) : $this->sekarang();

        return (new DetektorKeterlambatanPerjalanan)->deteksi($sekarang);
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

        if (! $this->mutuLayak($jadwal)) {
            throw $galat('Hasil pemeriksaan mutu batch produksi belum Layak, keberangkatan ditolak.');
        }

        $adaAktif = NotifikasiPerjalanan::query()->where('jadwal_distribusi_id', $jadwal->id)->aktif()->exists();

        if ($adaAktif) {
            throw $galat('Sudah ada perjalanan aktif untuk jadwal distribusi ini.');
        }
    }

    /** @return array{estimasi_tiba: Carbon, estimasi_menit: int, estimasi_sumber: string} */
    private function ringkasanEstimasi(EstimasiTiba $estimasi): array
    {
        return [
            'estimasi_tiba' => $estimasi->tiba,
            'estimasi_menit' => $estimasi->menit,
            'estimasi_sumber' => $estimasi->sumber,
        ];
    }

    private function mutuLayak(JadwalDistribusi $jadwal): bool
    {
        return $jadwal->jadwalProduksi !== null && $jadwal->jadwalProduksi->isLayakDistribusi();
    }

    private function kunciJadwal(int $id): JadwalDistribusi
    {
        return JadwalDistribusi::query()->whereKey($id)->lockForUpdate()->firstOrFail();
    }
}
