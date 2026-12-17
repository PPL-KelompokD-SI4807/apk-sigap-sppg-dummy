<?php

namespace Tests\Browser;

use App\Models\JadwalDistribusi;
use App\Models\NotifikasiPerjalanan;
use App\Models\TitikLayanan;
use Tests\Browser\Support\KasusDusk;

/** PBI 02, SCRUM-14. */
class Pbi02NotifikasiPerjalananTest extends KasusDusk
{
    public function test_kepala_membuka_riwayat_dan_rincian_notifikasi_perjalanan(): void
    {
        $titik = $this->buat(TitikLayanan::factory(), ['nama' => 'Sekolah Uji Perjalanan']);
        $jadwal = $this->buat(JadwalDistribusi::factory()->berangkat(), [
            'titik_layanan_id' => $titik->id,
            'tanggal_distribusi' => now('Asia/Jakarta')->toDateString(),
        ]);
        $notifikasi = $this->buat(NotifikasiPerjalanan::factory(), [
            'jadwal_distribusi_id' => $jadwal->id,
            'dipicu_oleh' => $this->operator->id,
            'pesan' => 'Notifikasi uji untuk PIC sekolah.',
        ]);

        $this->periksaDetail(['/notifikasi-perjalanan', $notifikasi->id, 'Sekolah Uji Perjalanan', 'Terkirim', '30 menit', 'Notifikasi uji untuk PIC sekolah.']);
    }
}
