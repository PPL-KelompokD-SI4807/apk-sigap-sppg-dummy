<?php

namespace App\Services\Notification;

use App\Enums\KategoriPengeluaran;

/** Pesan event persetujuan menu/pengeluaran dan ambang anggaran. */
final class PesanPersetujuanAnggaran extends PenyusunPesanEvent
{
    public function menuDiajukan(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $id = (int) $this->int($p, 'id');

        $html = sprintf(
            "<b>Menu menunggu persetujuan</b>\n%s\nBiaya per porsi Rp %s x %s porsi = total Rp %s.",
            $this->e($this->str($p, 'namaMenu', 'nama_menu')),
            $this->e($this->num($p, 'biayaPerPorsi', 'biaya_per_porsi')),
            $this->e($this->num($p, 'jumlahPorsi', 'jumlah_porsi')),
            $this->e($this->num($p, 'totalBiaya', 'total_biaya')),
        );

        return $this->message(new IsiPesanEvent($konteks, "menu_diajukan:{$sppgId}:{$id}", $html), ['Lihat di Mini App', "/persetujuan-menu/{$id}?sppg={$sppgId}"]);
    }

    public function menuDiputuskan(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $id = (int) $this->int($p, 'id');
        $keputusan = $this->str($p, 'keputusan');
        $label = match ($keputusan) {
            'disetujui' => 'DISETUJUI',
            'ditolak' => 'DITOLAK',
            'perlu_revisi' => 'PERLU REVISI',
            default => 'DIPUTUSKAN',
        };
        $catatan = mb_substr($this->str($p, 'catatan'), 0, 300);

        $html = sprintf(
            "<b>Menu %s</b>\n%s (Rp %s per porsi, %s porsi, total Rp %s).%s",
            $label,
            $this->e($this->str($p, 'namaMenu', 'nama_menu')),
            $this->e($this->num($p, 'biayaPerPorsi', 'biaya_per_porsi')),
            $this->e($this->num($p, 'jumlahPorsi', 'jumlah_porsi')),
            $this->e($this->num($p, 'totalBiaya', 'total_biaya')),
            $catatan !== '' ? "\nCatatan investor: ".$this->e($catatan) : '',
        );

        return $this->message(new IsiPesanEvent($konteks, "menu_diputuskan:{$sppgId}:{$id}:{$keputusan}", $html), ['Lihat di Mini App', "/persetujuan-menu/{$id}?sppg={$sppgId}"]);
    }

    /**
     * Pengeluaran menunggu persetujuan investor. TANPA `uraian` (teks bebas): kategori, nominal, tanggal,
     * serapan/sisa anggaran periode. Dedup per pengeluaran + versi (pengajuan ulang setelah diubah tetap terkirim).
     *
     */
    public function pengeluaranDiajukan(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $id = (int) $this->int($p, 'id');
        $versi = (int) ($this->int($p, 'versi') ?? 1);
        $kategori = $this->str($p, 'kategori');
        $label = KategoriPengeluaran::tryFrom($kategori)?->label() ?? $kategori;
        $anggaran = (int) ($this->int($p, 'anggaran') ?? 0);
        $terpakai = (int) ($this->int($p, 'terpakai') ?? 0);
        $serapan = $anggaran > 0
            ? sprintf('Periode %s: serapan %s%% (Rp %s dari Rp %s), sisa Rp %s.', $this->e($this->str($p, 'periode')), $this->e($this->fmt(round($terpakai * 100 / $anggaran, 2))), $this->e($this->fmt($terpakai)), $this->e($this->fmt($anggaran)), $this->e($this->fmt($anggaran - $terpakai)))
            : sprintf('Periode %s: belum ada dana yang dicairkan.', $this->e($this->str($p, 'periode')));

        $html = sprintf(
            "<b>Pengeluaran menunggu persetujuan</b>\n%s Rp %s (%s).\n%s",
            $this->e($label),
            $this->e($this->num($p, 'nominal')),
            $this->e($this->str($p, 'tanggal')),
            $serapan,
        );

        return $this->message(new IsiPesanEvent($konteks, "pengeluaran_diajukan:{$sppgId}:{$id}:{$versi}", $html), ['Lihat di Mini App', "/keuangan/pengeluaran/{$id}?sppg={$sppgId}"]);
    }

    public function anggaran(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $periode = $this->str($p, 'periode');
        $persen = $this->num($p, 'persen', 'persentase', 'serapanPersen', 'serapan_persen');
        $anggaran = $this->num($p, 'anggaran', 'totalPencairan');
        $terpakai = $this->num($p, 'terpakai', 'totalPengeluaran');
        $sisaRaw = $this->int($p, 'sisa', 'sisaAnggaran', 'sisa_anggaran');
        $judul = match ($name) {
            'AnggaranMencapai80' => 'Serapan anggaran mencapai 80%',
            'AnggaranMencapai100' => 'Serapan anggaran mencapai 100%',
            default => 'Pengeluaran MELAMPAUI dana pencairan',
        };

        $sisa = match (true) {
            $sisaRaw === null => '',
            $sisaRaw < 0 => ', kelebihan Rp '.$this->e($this->fmt(abs($sisaRaw))),
            default => ', sisa Rp '.$this->e($this->fmt($sisaRaw)),
        };

        $html = sprintf(
            "<b>%s</b>\nPeriode %s: serapan %s%%%s%s.",
            $judul,
            $this->e($periode),
            $this->e($persen !== '' ? $persen : '-'),
            $terpakai !== '' && $anggaran !== '' ? ' (Rp '.$this->e($terpakai).' dari Rp '.$this->e($anggaran).')' : '',
            $sisa,
        );

        return $this->message(new IsiPesanEvent($konteks, "{$name}:{$sppgId}:{$periode}", $html), ['Buka Keuangan', '/keuangan?sppg='.$sppgId]);
    }

}
