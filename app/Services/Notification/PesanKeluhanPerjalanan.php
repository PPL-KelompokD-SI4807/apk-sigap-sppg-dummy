<?php

namespace App\Services\Notification;

use App\Enums\KategoriKeluhan;
use App\Enums\Role;
use App\Models\NotifikasiPerjalanan;

/** Pesan event keluhan kritis, perjalanan, dan distribusi diterima. */
final class PesanKeluhanPerjalanan extends PenyusunPesanEvent
{
    public function keluhanKritis(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];

        $html = sprintf(
            "%s\n%s\nSegera tindak lanjuti.",
            $this->kepalaKeluhan($p),
            $this->e(mb_substr($this->str($p, 'deskripsi'), 0, 150)),
        );

        return (new NotificationMessage(new IsiPesanEvent($konteks, "keluhan:{$sppgId}:".$this->int($p, 'id'), $html)))
            ->denganRoles($this->tanpaInvestor(self::RECIPIENTS[$name]))
            ->denganTombol('Buka Keluhan', '/keluhan?sppg='.$sppgId)
            ->denganFallbackAdmin();
    }

    /**
     * Varian investor: hanya kategori + titik layanan; TANPA deskripsi (teks bebas pelapor, dapat memuat
     * nama anak/kontak). Dedup terpisah dari varian lengkap.
     *
     */
    public function keluhanKritisInvestor(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];

        $html = $this->kepalaKeluhan($p)."\nKepala SPPG sedang menindaklanjuti. Lihat ringkasan di Mini App.";

        return (new NotificationMessage(new IsiPesanEvent($konteks, "keluhan_investor:{$sppgId}:".$this->int($p, 'id'), $html)))
            ->denganRoles([Role::Investor])
            ->denganTombol('Buka Keluhan', '/keluhan?sppg='.$sppgId);
    }

    public function perjalanan(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $id = (int) $this->int($p, 'id');
        $titik = $this->e($this->str($p, 'titikLayananNama', 'titik_layanan_nama'));
        $tujuan = $this->tujuanPic($p);
        $html = $this->htmlPerjalanan($konteks, $tujuan, $titik);

        // PIC terhubung -> PIC; selain itu Kepala SPPG. Keterlambatan selalu juga ke Kepala SPPG.
        return (new NotificationMessage(new IsiPesanEvent($konteks, "{$name}:{$sppgId}:{$id}", $html)))
            ->denganRoles($tujuan->kePic && $name !== 'PerjalananTerlambat' ? [] : self::RECIPIENTS[$name])
            ->denganChatIds($tujuan->kePic ? [$tujuan->chatId] : [])
            ->denganTombol('Buka Notifikasi Perjalanan', '/notifikasi-perjalanan')
            ->denganTrack($name === 'PerjalananDimulai' && $tujuan->kePic ? ['type' => DeliveryTracker::PERJALANAN, 'id' => $id] : null);
    }

    /**
     * Konfirmasi singkat ke PIC: nama titik dan waktu terima saja (tanpa data pribadi). PIC belum terhubung ->
     * Kepala SPPG (status "dialihkan_ke_kepala" sudah dicatat saat event dibuat, jadi tidak dilacak).
     *
     */
    public function distribusiDiterima(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $jadwalId = (int) $this->int($p, 'jadwalDistribusiId', 'jadwal_distribusi_id');
        $titik = $this->e($this->str($p, 'titikLayananNama', 'titik_layanan_nama'));
        $tujuan = $this->tujuanPic($p);
        $waktu = $this->time($this->str($p, 'waktuTerima', 'waktu_terima'));
        $isi = "Makanan MBG untuk {$titik} tercatat diterima pukul {$waktu} WIB. Terima kasih.";

        return (new NotificationMessage(new IsiPesanEvent($konteks, "{$name}:{$sppgId}:{$jadwalId}", $tujuan->kePic
            ? "<b>SiGAP SPPG</b>\n{$isi}"
            : "<b>Distribusi diterima</b>\n{$isi}\nPIC titik layanan belum menghubungkan Telegram, konfirmasi dialihkan ke Anda.")))
            ->denganRoles($tujuan->kePic ? [] : self::RECIPIENTS[$name])
            ->denganChatIds($tujuan->kePic ? [$tujuan->chatId] : [])
            ->denganTombol('Buka Jadwal Distribusi', '/jadwal')
            ->denganTrack($tujuan->kePic ? ['type' => DeliveryTracker::DISTRIBUSI_DITERIMA, 'id' => $jadwalId] : null);
    }

    /** Kepala pesan keluhan kritis: kategori + titik layanan (tanpa deskripsi). */
    private function kepalaKeluhan(array $p): string
    {
        $kategori = $this->str($p, 'kategori');
        $label = KategoriKeluhan::tryFrom($kategori)?->label() ?? $kategori;
        $titik = $this->str($p, 'titikLayananNama', 'titik_layanan_nama');

        return sprintf('<b>Keluhan KRITIS</b>: %s%s', $this->e($label), $titik !== '' ? ' di '.$this->e($titik) : '');
    }

    private function htmlPerjalanan(KonteksEvent $konteks, TujuanPic $tujuan, string $titik): string
    {
        $p = $konteks->p;
        $eta = $this->time($this->str($p, 'estimasiTiba', 'estimasi_tiba'));

        if ($konteks->name === 'PerjalananTiba') {
            return "<b>SiGAP SPPG</b>\nMobil SPPG tercatat tiba di {$titik}.";
        }

        if ($konteks->name !== 'PerjalananDimulai') {
            return "<b>Perjalanan terlambat</b>\nMobil SPPG menuju {$titik} belum tiba; estimasi {$eta} WIB terlewati.";
        }

        $pesan = (string) (NotifikasiPerjalanan::query()->withoutGlobalScopes()->whereKey((int) $this->int($p, 'id'))->value('pesan') ?? '');
        $isi = $pesan !== '' ? $this->e($pesan) : "Mobil SPPG berangkat menuju {$titik}, estimasi tiba {$eta} WIB.";

        return $tujuan->kePic
            ? "<b>SiGAP SPPG</b>\n{$isi}"
            : "<b>Perjalanan dimulai</b>\n{$isi}\nPIC titik layanan belum menghubungkan Telegram, notifikasi dialihkan ke Anda.";
    }
}
