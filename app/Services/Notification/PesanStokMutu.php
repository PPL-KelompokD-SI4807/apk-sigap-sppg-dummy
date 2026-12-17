<?php

namespace App\Services\Notification;

/** Pesan event stok, kedaluwarsa, kekurangan bahan, dan mutu tidak layak. */
final class PesanStokMutu extends PenyusunPesanEvent
{
    public function stokMenipis(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $html = $this->barisBahan($p, "<b>Stok menipis</b>\n%s: sisa %s %s (minimum %s %s). Segera lakukan pengadaan.", [
            $this->e($this->num($p, 'stokMinimum', 'stok_minimum')),
            $this->e($this->str($p, 'satuan')),
        ]);

        return $this->message(new IsiPesanEvent($konteks, "stok:{$sppgId}:".$this->int($p, 'bahanBakuId', 'bahan_baku_id').':'.$this->today(), $html), ['Buka Bahan Baku', '/bahan-baku']);
    }

    public function kedaluwarsa(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $sisa = $this->int($p, 'sisaHari', 'sisa_hari') ?? 0;
        $tanggal = $this->str($p, 'tanggalKedaluwarsa', 'tanggal_kedaluwarsa');
        $keterangan = match (true) {
            $sisa < 0 => "sudah kedaluwarsa sejak {$tanggal}",
            $sisa === 0 => "kedaluwarsa hari ini ({$tanggal})",
            default => "kedaluwarsa dalam {$sisa} hari ({$tanggal})",
        };

        $html = $this->barisBahan($p, "<b>Bahan akan kedaluwarsa</b>\n%s (stok %s %s) %s.", [$this->e($keterangan)]);

        return $this->message(new IsiPesanEvent($konteks, "kedaluwarsa:{$sppgId}:".$this->int($p, 'bahanBakuId', 'bahan_baku_id').":{$tanggal}:".$this->today(), $html), ['Buka Bahan Baku', '/bahan-baku']);
    }

    public function kekuranganBahan(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $items = is_array($p['kekurangan'] ?? null) ? $p['kekurangan'] : [];
        $lines = [];

        foreach (array_slice($items, 0, 8) as $item) {
            if (is_array($item)) {
                $lines[] = sprintf('- %s: kurang %s %s', $this->e((string) ($item['nama'] ?? '-')), $this->e($this->fmt($item['kekurangan'] ?? 0)), $this->e((string) ($item['satuan'] ?? '')));
            }
        }

        if (count($items) > 8) {
            $lines[] = '- dan '.(count($items) - 8).' bahan lain';
        }

        $html = sprintf(
            "<b>Kekurangan bahan</b> untuk produksi %s (%s, %s porsi):\n%s",
            $this->e($this->str($p, 'namaMenu', 'nama_menu')),
            $this->e($this->str($p, 'tanggalProduksi', 'tanggal_produksi')),
            $this->e($this->num($p, 'targetPorsi', 'target_porsi')),
            implode("\n", $lines),
        );

        $key = "kekurangan:{$sppgId}:".$this->int($p, 'jadwalProduksiId', 'jadwal_produksi_id').':'.md5((string) json_encode($items));

        return $this->message(new IsiPesanEvent($konteks, $key, $html), ['Buka Jadwal', '/jadwal']);
    }

    public function mutuTidakLayak(KonteksEvent $konteks): NotificationMessage
    {
        [$name, $sppgId, $p] = [$konteks->name, $konteks->sppgId, $konteks->p];
        $tindakan = $this->str($p, 'tindakanKorektif', 'tindakan_korektif');
        $ditahan = $this->int($p, 'jumlahDistribusiDitahan', 'jumlah_distribusi_ditahan') ?? 0;

        $html = sprintf(
            "<b>Hasil pemeriksaan mutu TIDAK LAYAK</b>\nBatch %s (%s).%s%s",
            $this->e($this->str($p, 'namaMenu', 'nama_menu')),
            $this->e($this->str($p, 'tanggalProduksi', 'tanggal_produksi')),
            $ditahan > 0 ? "\n{$ditahan} jadwal distribusi ditahan." : '',
            $tindakan !== '' ? "\nTindakan korektif: ".$this->e(mb_substr($tindakan, 0, 200)) : '',
        );

        $id = $this->int($p, 'pemeriksaanMutuId', 'pemeriksaan_mutu_id', 'id');

        return $this->message(new IsiPesanEvent($konteks, "mutu:{$sppgId}:{$id}", $html), ['Buka Pemeriksaan Mutu', '/mutu']);
    }

    /** Baris nama/stok/satuan bahan yang sudah di-escape, diikuti argumen tambahan format. */
    private function barisBahan(array $p, string $format, array $tambahan): string
    {
        return sprintf($format, $this->e($this->str($p, 'nama')), $this->e($this->num($p, 'stok')), $this->e($this->str($p, 'satuan')), ...$tambahan);
    }
}
