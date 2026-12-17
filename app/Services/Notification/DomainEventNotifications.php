<?php

namespace App\Services\Notification;

use App\Enums\Role;

/**
 * Pemetaan event domain -> NotificationMessage (penerima berbasis peran + isi pesan aman).
 * Sumber kebenaran tabel penerima: docs/api/notifikasi.md. Isi pesan per kelompok event disusun
 * PesanStokMutu, PesanKeluhanPerjalanan, PesanRekapBukti, dan PesanPersetujuanAnggaran.
 *
 * Event dicocokkan berdasarkan NAMA KELAS PENDEK (App\Events\<Nama>) dan dibaca dari properti
 * publiknya, sehingga event grup lain yang belum ada cukup mengikuti nama + properti yang
 * didokumentasikan. Isi pesan diminimalkan (tanpa nomor telepon/chat id/NIK).
 */
class DomainEventNotifications
{
    /** Event yang didengarkan (didaftarkan hanya bila kelas App\Events\<nama> ada saat boot). */
    public const EVENTS = [
        'StokMenipis', 'BahanAkanKedaluwarsa', 'KekuranganBahan', 'MutuTidakLayak', 'KeluhanKritis',
        'PerjalananDimulai', 'PerjalananTiba', 'PerjalananTerlambat', 'DistribusiDiterima', 'RekapHarianDibuat',
        'BuktiDistribusiDicatat', 'DistribusiTerlambat', 'BuktiDistribusiBelumMasuk',
        'AnggaranMencapai80', 'AnggaranMencapai100', 'AnggaranMelampaui',
        'MenuDiajukan', 'MenuDiputuskan', 'PengeluaranDiajukan',
    ];

    /** Peran penerima per event (PIC titik layanan untuk perjalanan ditangani khusus). */
    public const RECIPIENTS = [
        'StokMenipis' => [Role::StafGudang, Role::KepalaSppg],
        'BahanAkanKedaluwarsa' => [Role::StafGudang, Role::KepalaSppg],
        'KekuranganBahan' => [Role::StafGudang, Role::KepalaSppg],
        'MutuTidakLayak' => [Role::KepalaSppg, Role::AhliGizi],
        // Investor (R-06b-2) menerima varian TANPA deskripsi keluhan (teks bebas pelapor).
        'KeluhanKritis' => [Role::KepalaSppg, Role::AhliGizi, Role::Investor],
        'PerjalananDimulai' => [Role::KepalaSppg],
        'PerjalananTiba' => [Role::KepalaSppg],
        'PerjalananTerlambat' => [Role::KepalaSppg],
        // PIC titik layanan menerima konfirmasi; PIC belum terhubung -> Kepala SPPG (sama seperti FR-12).
        'DistribusiDiterima' => [Role::KepalaSppg],
        'RekapHarianDibuat' => [Role::KepalaSppg, Role::AhliGizi, Role::Akuntan],
        'BuktiDistribusiDicatat' => [Role::KepalaSppg],
        'DistribusiTerlambat' => [Role::KepalaSppg],
        'BuktiDistribusiBelumMasuk' => [Role::KepalaSppg],
        'AnggaranMencapai80' => [Role::Akuntan, Role::KepalaSppg, Role::Investor],
        'AnggaranMencapai100' => [Role::Akuntan, Role::KepalaSppg, Role::Investor],
        // Tidak ke investor: selalu terpancar bersamaan dengan 100% (notifikasi ganda).
        'AnggaranMelampaui' => [Role::Akuntan, Role::KepalaSppg],
        // Investor dicari lewat pivot investor_sppg (NotificationService), bukan users.sppg_id.
        'MenuDiajukan' => [Role::Investor],
        'MenuDiputuskan' => [Role::AhliGizi],
        'PengeluaranDiajukan' => [Role::Investor],
    ];

    /** Event kritis: bila tidak ada penerima peran, kirim ke Admin (Risiko 10 proposal). */
    public const FALLBACK_ADMIN = ['MutuTidakLayak', 'KeluhanKritis'];

    /** @return list<class-string> */
    public static function registeredEventClasses(): array
    {
        return array_values(array_filter(
            array_map(fn (string $name) => 'App\\Events\\'.$name, self::EVENTS),
            fn (string $class) => class_exists($class),
        ));
    }

    /**
     * Semua pesan untuk satu event (satu per varian isi). KeluhanKritis: varian lengkap untuk kepala/ahli gizi dan
     * varian tanpa deskripsi untuk investor; dedup keduanya terpisah.
     *
     * @return list<NotificationMessage>
     */
    public function buildAll(object $event): array
    {
        $utama = $this->build($event);

        if ($utama === null) {
            return [];
        }

        $konteks = class_basename($event) === 'KeluhanKritis' ? $this->konteks($event) : null;

        if ($konteks !== null) {
            return [$utama, (new PesanKeluhanPerjalanan)->keluhanKritisInvestor($konteks)];
        }

        return [$utama];
    }

    public function build(object $event): ?NotificationMessage
    {
        if (! in_array(class_basename($event), self::EVENTS, true)) {
            return null;
        }

        $konteks = $this->konteks($event);

        return $konteks === null ? null : $this->petakan($konteks);
    }

    private function konteks(object $event): ?KonteksEvent
    {
        $p = get_object_vars($event);
        $sppgId = null;

        foreach (['sppgId', 'sppg_id'] as $key) {
            if (isset($p[$key]) && is_numeric($p[$key])) {
                $sppgId = (int) $p[$key];
                break;
            }
        }

        return $sppgId === null ? null : new KonteksEvent(class_basename($event), $sppgId, $p);
    }

    private function petakan(KonteksEvent $konteks): NotificationMessage
    {
        return match ($konteks->name) {
            'StokMenipis' => (new PesanStokMutu)->stokMenipis($konteks),
            'BahanAkanKedaluwarsa' => (new PesanStokMutu)->kedaluwarsa($konteks),
            'KekuranganBahan' => (new PesanStokMutu)->kekuranganBahan($konteks),
            'MutuTidakLayak' => (new PesanStokMutu)->mutuTidakLayak($konteks),
            'KeluhanKritis' => (new PesanKeluhanPerjalanan)->keluhanKritis($konteks),
            'PerjalananDimulai', 'PerjalananTiba', 'PerjalananTerlambat' => (new PesanKeluhanPerjalanan)->perjalanan($konteks),
            'DistribusiDiterima' => (new PesanKeluhanPerjalanan)->distribusiDiterima($konteks),
            'RekapHarianDibuat' => (new PesanRekapBukti)->rekap($konteks),
            'BuktiDistribusiDicatat' => (new PesanRekapBukti)->buktiDistribusi($konteks),
            'DistribusiTerlambat' => (new PesanRekapBukti)->distribusiTerlambat($konteks),
            'BuktiDistribusiBelumMasuk' => (new PesanRekapBukti)->buktiBelumMasuk($konteks),
            'MenuDiajukan' => (new PesanPersetujuanAnggaran)->menuDiajukan($konteks),
            'MenuDiputuskan' => (new PesanPersetujuanAnggaran)->menuDiputuskan($konteks),
            'PengeluaranDiajukan' => (new PesanPersetujuanAnggaran)->pengeluaranDiajukan($konteks),
            default => (new PesanPersetujuanAnggaran)->anggaran($konteks),
        };
    }
}
