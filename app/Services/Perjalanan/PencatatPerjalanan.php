<?php

namespace App\Services\Perjalanan;

use App\Enums\StatusJadwalDistribusi;
use App\Enums\StatusKirim;
use App\Enums\StatusPerjalanan;
use App\Models\JadwalDistribusi;
use App\Models\NotifikasiPerjalanan;
use App\Models\TitikLayanan;
use App\Models\User;
use Carbon\Carbon;

/** Pencatatan baris notifikasi perjalanan + penyelarasan status jadwal (di transaksi pemanggil). */
final class PencatatPerjalanan
{
    public function __construct(
        private readonly PenghitungEstimasiPerjalanan $penghitung,
        private readonly string $zona,
    ) {}

    /** Rencana keberangkatan terhitung dari opsi (tanpa menyimpan). */
    public function rencana(JadwalDistribusi $jadwal, OpsiBerangkat $opsi): RencanaBerangkat
    {
        $titik = $jadwal->titikLayanan;
        $berangkat = $opsi->berangkat !== null
            ? Carbon::instance($opsi->berangkat)->setTimezone($this->zona)
            : Carbon::now($this->zona);
        $estimasi = $this->penghitung->hitung($jadwal, $titik, new MasukanEstimasi($berangkat, $opsi->manualMenit));

        return new RencanaBerangkat($titik, $berangkat, $estimasi);
    }

    /** Simpan notifikasi berstatus "berangkat"; jadwal "siap" ikut menjadi "berangkat". */
    public function catat(User $pemicu, JadwalDistribusi $jadwal, OpsiBerangkat $opsi): NotifikasiPerjalanan
    {
        $rencana = $this->rencana($jadwal, $opsi);

        $notifikasi = new NotifikasiPerjalanan;
        $notifikasi->forceFill(['sppg_id' => $jadwal->sppg_id]);
        $notifikasi->fill($this->isiIdentitas($pemicu, $jadwal, $rencana) + $this->isiWaktu($jadwal, $rencana));
        $notifikasi->save();

        // Satu transaksi: memicu dari jadwal "siap" ikut membuat jadwal "berangkat" (tanpa pesan kedua).
        if ($jadwal->status === StatusJadwalDistribusi::Siap) {
            $jadwal->status = StatusJadwalDistribusi::Berangkat;
            $jadwal->save();
        }

        return $notifikasi;
    }

    /** @return array<string, mixed> */
    private function isiIdentitas(User $pemicu, JadwalDistribusi $jadwal, RencanaBerangkat $rencana): array
    {
        return [
            'jadwal_distribusi_id' => $jadwal->id,
            'titik_layanan_id' => $rencana->titikId(),
            'dipicu_oleh' => $pemicu->getKey(),
            'status_perjalanan' => StatusPerjalanan::Berangkat,
        ] + $this->statusKirimPic($rencana->titik);
    }

    /** @return array<string, mixed> */
    private function isiWaktu(JadwalDistribusi $jadwal, RencanaBerangkat $rencana): array
    {
        return $rencana->isiWaktu() + [
            'pesan' => $this->penghitung->susunPesan($jadwal, $rencana->titik, $rencana),
        ];
    }

    /** @return array<string, mixed> */
    private function statusKirimPic(TitikLayanan $titik): array
    {
        $pic = $titik->picTerhubung();

        return [
            'penerima_chat_id' => $pic ? $titik->pic_telegram_chat_id : null,
            'dialihkan_ke_kepala' => ! $pic,
            // FR-12: PIC belum terhubung -> dialihkan ke Kepala SPPG dan dicatat "tidak terkirim".
            'status_kirim' => $pic ? StatusKirim::Menunggu : StatusKirim::TidakTerkirim,
        ];
    }
}
