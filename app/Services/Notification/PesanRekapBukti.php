<?php

namespace App\Services\Notification;


/** Pesan event rekap harian dan bukti distribusi. */
final class PesanRekapBukti extends PenyusunPesanEvent
{
    public function rekap(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $r = is_array($p['ringkasan'] ?? null) ? $p['ringkasan'] : [];
        $g = fn (string $path) => $this->e($this->fmt(data_get($r, $path, 0)));

        $html = implode("\n", [
            '<b>Rekap Harian '.$this->e($this->str($p, 'tanggal')).'</b>',
            "Porsi: {$g('porsi.realisasi')}/{$g('porsi.target')} ({$g('porsi.capaian_persen')}%)",
            "Mutu: {$g('mutu.layak')} layak, {$g('mutu.tidak_layak')} tidak layak, {$g('mutu.belum_diperiksa')} belum diperiksa",
            "Distribusi: {$g('distribusi.tiba')}/{$g('distribusi.total')} tiba, {$g('distribusi.terlambat')} terlambat",
            "Keluhan: {$g('keluhan.baru')} baru, {$g('keluhan.kritis')} kritis, {$g('keluhan.terbuka')} terbuka",
            "Stok: {$g('stok.menipis')} menipis, {$g('stok.akan_kedaluwarsa')} akan kedaluwarsa",
            "Anggaran: serapan {$g('keuangan.serapan_persen')}%, sisa Rp {$g('keuangan.sisa_anggaran')}",
            "Sisa makanan: {$g('sisa_makanan_kg')} kg",
        ]);

        $id = (int) $this->int($p, 'id');

        // Kirim ulang disengaja (menit berbeda) tetap terkirim; event ganda di menit yang sama tidak.
        return (new NotificationMessage(new IsiPesanEvent($konteks, "rekap:{$sppgId}:{$id}:".now()->format('YmdHi'), $html)))
            ->denganRoles(self::RECIPIENTS[$name])
            ->denganTombol('Buka Rekap Harian', '/rekap-harian')
            ->denganTrack(['type' => DeliveryTracker::REKAP, 'id' => $id]);
    }

    public function buktiDistribusi(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $diterima = $this->num($p, 'porsiDiterima', 'porsi_diterima');
        $dikirim = $this->num($p, 'porsiDikirim', 'porsi_dikirim', 'jumlahPorsi', 'jumlah_porsi');
        $terlambat = (bool) ($p['terlambat'] ?? false);
        $menit = $this->int($p, 'menitKeterlambatan', 'menit_keterlambatan');

        $html = sprintf(
            "<b>Bukti distribusi tercatat</b>\n%s: %s porsi diterima%s.%s",
            $this->e($this->str($p, 'titikLayananNama', 'titik_layanan_nama')),
            $this->e($diterima),
            $dikirim !== '' ? ' dari '.$this->e($dikirim).' dikirim' : '',
            $terlambat ? ' Terlambat'.($menit ? " {$menit} menit" : '').'.' : '',
        );

        $key = "bukti:{$sppgId}:".($this->int($p, 'id', 'buktiDistribusiId') ?? $this->int($p, 'jadwalDistribusiId', 'jadwal_distribusi_id'));

        return $this->message(new IsiPesanEvent($konteks, $key, $html), ['Buka Bukti Distribusi', '/bukti-distribusi']);
    }

    public function distribusiTerlambat(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $menit = $this->int($p, 'menitKeterlambatan', 'menit_keterlambatan');
        $tiba = $this->str($p, 'waktuTiba', 'waktu_tiba');
        $acuan = $this->str($p, 'acuanTiba', 'acuan_tiba');

        $html = sprintf(
            "<b>Distribusi terlambat</b>\n%s: tiba %s WIB%s%s.",
            $this->e($this->str($p, 'titikLayananNama', 'titik_layanan_nama')),
            $this->e($this->time($tiba)),
            $menit ? ", terlambat {$menit} menit" : '',
            $acuan !== '' ? ' dari acuan '.$this->e($this->time($acuan)).' WIB' : '',
        );

        $key = "distribusi_terlambat:{$sppgId}:".$this->int($p, 'jadwalDistribusiId', 'jadwal_distribusi_id', 'id');

        return $this->message(new IsiPesanEvent($konteks, $key, $html), ['Buka Bukti Distribusi', '/bukti-distribusi']);
    }

    /**
     * Bukti belum masuk N menit setelah jam rencana tiba (event dari agen lain; dibaca defensif).
     *
     */
    public function buktiBelumMasuk(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $rencana = $this->str($p, 'jamRencanaTiba', 'jam_rencana_tiba', 'acuanTiba', 'acuan_tiba');
        $menit = $this->int($p, 'menitSejakRencana', 'menit_sejak_rencana', 'menitKeterlambatan', 'menit_keterlambatan');
        $titik = $this->namaTitik($p);

        $html = sprintf(
            "<b>Bukti distribusi belum masuk</b>\nJadwal distribusi ke %s belum memiliki bukti serah terima%s%s.",
            $this->e($titik !== '' ? $titik : 'titik layanan'),
            $rencana !== '' ? ' (rencana tiba '.$this->e(strlen($rencana) > 8 ? $this->time($rencana) : mb_substr($rencana, 0, 5)).' WIB)' : '',
            $menit ? ", lewat {$menit} menit" : '',
        );

        $key = "bukti_belum_masuk:{$sppgId}:".$this->int($p, 'jadwalDistribusiId', 'jadwal_distribusi_id', 'id');

        return $this->message(new IsiPesanEvent($konteks, $key, $html), ['Buka Bukti Distribusi', '/bukti-distribusi']);
    }

    private function namaTitik(array $p): string
    {
        $titik = $this->str($p, 'titikLayananNama', 'titik_layanan_nama');

        if ($titik === '' && is_array($p['titikLayanan'] ?? $p['titik_layanan'] ?? null)) {
            $titik = (string) (($p['titikLayanan'] ?? $p['titik_layanan'])['nama'] ?? '');
        }

        return $titik;
    }
}
