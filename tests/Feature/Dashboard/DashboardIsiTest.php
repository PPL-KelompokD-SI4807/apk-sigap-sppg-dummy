<?php

namespace Tests\Feature\Dashboard;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Tests\Support\DataUji;

/** Isi widget per peran (angka dihitung tangan dari fixture DashboardTestCase). */
class DashboardIsiTest extends DashboardTestCase
{
    private function widgets(User $user, string $query = '', int|string|null $header = null): DataUji
    {
        return new DataUji($this->sebagai($user, $header)->getJson(self::URL.$query)->assertOk()->json('data.widgets'));
    }

    public function test_kepala_sppg(): void
    {
        $w = $this->widgets($this->kepalaA);

        $this->assertSame(3, $w->nilai('jadwal_produksi_hari_ini', 'total'));
        $this->assertSame(2, $w->nilai('jadwal_produksi_hari_ini', 'aktif'));
        $this->assertSame(800, $w->nilai('jadwal_produksi_hari_ini', 'target_porsi'));
        $perStatus = array_column($w->nilai('jadwal_produksi_hari_ini', 'per_status'), 'jumlah', 'status');
        $this->assertEquals(['direncanakan' => 0, 'dimasak' => 1, 'selesai' => 1, 'dibatalkan' => 1], $perStatus);

        $porsi = $w->bagian('porsi_target_vs_realisasi');
        $this->assertSame(800, $porsi->nilai('target'));
        $this->assertSame(480, $porsi->nilai('realisasi'));
        $this->assertEquals(60.0, $porsi->nilai('capaian_persen'));
        $this->assertSame(1, $porsi->nilai('jadwal_dengan_log'));
        $this->assertSame(1, $porsi->nilai('jadwal_tanpa_log'));
        $this->assertSame(1.5, $porsi->nilai('sisa_makanan_kg'));
        $this->assertSame(500, $porsi->nilai('didistribusikan'));
        $this->assertSame(290, $porsi->nilai('diterima'));

        $titik = $w->bagian('distribusi_per_titik');
        $this->assertSame(['Posyandu Fiktif Dua', 'SDN Fiktif Satu'], $titik->nilai('labels'));
        $this->assertSame([200, 400], $titik->nilai('series', 'porsi_rencana'));
        $this->assertSame([0, 290], $titik->nilai('series', 'porsi_diterima'));
        $this->assertSame(1, $titik->nilai('items', 1, 'terlambat'));
        $this->assertSame(1, $titik->nilai('items', 1, 'jadwal_selesai'));

        $mutu = $w->bagian('mutu');
        $this->assertSame(['pemeriksaan' => 1, 'layak' => 1, 'tidak_layak' => 0, 'batch_belum_diperiksa' => 1], $mutu->nilai('hari_ini'));
        $this->assertSame(2, $mutu->nilai('bulan_berjalan', 'pemeriksaan'));
        $this->assertSame(1, $mutu->nilai('bulan_berjalan', 'tidak_layak'));
        $this->assertEquals(50.0, $mutu->nilai('persen_layak_bulan'));

        $keluhan = $w->bagian('keluhan_terbuka');
        $this->assertSame(2, $keluhan->nilai('terbuka'));
        $this->assertSame(1, $keluhan->nilai('baru'));
        $this->assertSame(1, $keluhan->nilai('diproses'));
        $this->assertSame(1, $keluhan->nilai('kritis_terbuka'));
        $this->assertSame(3, $keluhan->nilai('masuk_hari_ini'));
        $this->assertCount(7, $keluhan->nilai('tren', 'series', 'masuk'));
        $this->assertSame(3, $keluhan->nilai('tren', 'series', 'masuk', 6));

        $stok = $w->bagian('stok_kritis');
        $this->assertSame(3, $stok->nilai('total_bahan'));
        $this->assertSame(1, $stok->nilai('di_bawah_minimum'));
        $this->assertSame(1, $stok->nilai('sudah_kedaluwarsa'));
        $this->assertSame(1, $stok->nilai('akan_kedaluwarsa'));

        $this->assertWidgetKeuanganKepala($w);
    }

    public function test_ambang_80_persen_ditandai_pada_anggaran(): void
    {
        $this->pengeluaran($this->sppgA, 3_500_000, 'disetujui', 'peralatan', 'x.jpg');

        $a = $this->widgets($this->kepalaA)->bagian('anggaran');

        $this->assertEquals(85.0, $a->nilai('persen'));
        $this->assertSame('peringatan', $a->nilai('status'));
        $this->assertTrue($a->nilai('penanda', 'mencapai_ambang'));
        $this->assertFalse($a->nilai('penanda', 'mencapai_100'));

        $this->pengeluaran($this->sppgA, 2_000_000, 'disetujui', 'peralatan', 'y.jpg');
        $this->lewatiCache();
        $a = $this->widgets($this->kepalaA)->bagian('anggaran');
        $this->assertTrue($a->nilai('penanda', 'mencapai_100'));
        $this->assertTrue($a->nilai('penanda', 'melampaui'));
        $this->assertSame('melampaui', $a->nilai('status'));
    }

    public function test_pengeluaran_pembelian_dengan_nota_tidak_dihitung_tanpa_bukti(): void
    {
        $bahan = (int) DB::table('bahan_bakus')->where('sppg_id', $this->sppgA)->value('id');
        $pemasok = (int) DB::table('pemasoks')->where('sppg_id', $this->sppgA)->value('id');
        $pembelian = $this->ins('pembelian_bahans', [
            'sppg_id' => $this->sppgA, 'bahan_baku_id' => $bahan, 'pemasok_id' => $pemasok, 'tanggal_beli' => self::HARI, 'jumlah' => 1,
            'satuan' => 'kg', 'harga_satuan' => 1000, 'total' => 1000, 'nota_path' => 'uploads/pembelian/n.jpg', 'status' => 'terverifikasi',
        ]);
        $this->ins('pengeluarans', [
            'sppg_id' => $this->sppgA, 'tanggal' => self::HARI, 'kategori' => 'bahan_baku', 'uraian' => 'dari pembelian', 'nominal' => 1000,
            'status_persetujuan' => 'disetujui', 'versi' => 1, 'pembelian_bahan_id' => $pembelian,
        ]);
        $lampiranId = $this->pengeluaran($this->sppgA, 2000, 'disetujui', 'lainnya');
        $this->ins('lampirans', [
            'sppg_id' => $this->sppgA, 'lampiranable_type' => 'App\\Models\\Pengeluaran', 'lampiranable_id' => $lampiranId,
            'kategori' => 'nota', 'path' => 'uploads/z.jpg', 'mime' => 'image/jpeg', 'ukuran' => 10,
        ]);

        $n = $this->widgets($this->kepalaA)->bagian('bukti_nota');

        // 3 (fixture) + 2 baru = 5 dihitung; yang belum punya bukti tetap 2 (kedua pengeluaran baru punya bukti).
        $this->assertSame(5, $n->nilai('pengeluaran_dihitung'));
        $this->assertSame(2, $n->nilai('bukti_belum_ada', 'jumlah'));
    }

    public function test_ahli_gizi(): void
    {
        $w = $this->widgets($this->ahliGiziA);

        $this->assertSame(2, $w->nilai('menu_hari_ini', 'jumlah'));
        $this->assertEquals(['draf' => 1, 'diajukan' => 0, 'disetujui' => 1, 'ditolak' => 0, 'perlu_revisi' => 0], array_column($w->nilai('menu_hari_ini', 'per_status'), 'jumlah', 'status'));

        $gizi = $w->bagian('gizi_vs_standar');
        $this->assertSame(1, $gizi->nilai('sesuai'));
        $this->assertSame(0, $gizi->nilai('tidak_sesuai'));
        $this->assertSame(1, $gizi->nilai('tanpa_standar'));
        $this->assertTrue($gizi->nilaiAtau($gizi->nilai('items', 0, 'sesuai'), 'items', 1, 'sesuai'));

        $biaya = $w->bagian('biaya_per_porsi');
        $this->assertEquals(12500.0, $biaya->nilai('rata_rata'));
        $this->assertSame(1, $biaya->nilai('menu_tanpa_biaya'));

        $this->assertSame(1, $w->nilai('hasil_mutu', 'hari_ini', 'pemeriksaan'));
    }

    public function test_gizi_di_luar_standar_ditandai(): void
    {
        DB::table('menus')->where('id', $this->a['m1'])->update(['energi_kkal' => 800]);

        $item = new DataUji(collect($this->widgets($this->ahliGiziA)->nilai('gizi_vs_standar', 'items'))->firstWhere('menu_id', $this->a['m1']));

        $this->assertFalse($item->nilai('sesuai'));
        $this->assertSame('lebih', collect($item->nilai('zat'))->firstWhere('kolom', 'energi_kkal')['status']);
    }

    public function test_akuntan(): void
    {
        $w = $this->widgets($this->akuntanA);

        $p = $w->bagian('pencairan_vs_pengeluaran');
        $this->assertSame(10_000_000, $p->nilai('pencairan'));
        $this->assertSame(5_000_000, $p->nilai('pengeluaran'));
        $this->assertSame(2, $p->nilai('jumlah_pengeluaran'));
        $this->assertSame(5_000_000, $p->nilai('selisih'));
        $this->assertEquals(50.0, $p->nilai('persen'));

        $kategori = new DataUji(array_column($w->nilai('serapan_per_kategori', 'items'), null, 'kategori'));
        $this->assertSame(4_000_000, $kategori->nilai('bahan_baku', 'nominal'));
        $this->assertEquals(80.0, $kategori->nilai('bahan_baku', 'persen_dari_terpakai'));
        $this->assertSame(1_000_000, $kategori->nilai('energi', 'nominal'));
        $this->assertSame(0, $kategori->nilai('transportasi', 'nominal'));

        $this->assertSame(['jumlah' => 1, 'nominal' => 500_000], $w->nilai('pengeluaran_menunggu', 'pengeluaran'));
        $this->assertSame(0, $w->nilai('pengeluaran_menunggu', 'pembelian_menunggu_verifikasi', 'jumlah'));

        $tren = $w->bagian('selisih_tren');
        $this->assertSame(10_000_000, $tren->nilai('series', 'pencairan', 6));
        $this->assertSame(5_000_000, $tren->nilai('series', 'pengeluaran', 6));
        $this->assertSame(5_000_000, $tren->nilai('total_selisih'));
        $this->assertSame(0, $tren->nilai('series', 'pencairan', 0));

        $this->assertSame(2, $w->nilai('bukti_nota', 'bukti_belum_ada', 'jumlah'));
    }

    public function test_staf_gudang(): void
    {
        $w = $this->widgets($this->stafGudangA);

        $this->assertSame(3, $w->nilai('stok_per_bahan', 'total_bahan'));
        $this->assertSame('Beras Fiktif', $w->nilai('stok_per_bahan', 'terendah', 0, 'nama'));
        $this->assertSame(3, array_sum(array_column($w->nilai('stok_per_bahan', 'per_kategori'), 'jumlah')));

        $this->assertSame(1, $w->nilai('stok_di_bawah_minimum', 'jumlah'));
        $this->assertSame(['Beras Fiktif'], array_column($w->nilai('stok_di_bawah_minimum', 'items'), 'nama'));

        $k = $w->bagian('stok_mendekati_kedaluwarsa');
        $this->assertSame(1, $k->nilai('sudah_kedaluwarsa'));
        $this->assertSame(1, $k->nilai('akan_kedaluwarsa'));
        $this->assertSame(['Telur Fiktif', 'Beras Fiktif'], array_column($k->nilai('items'), 'nama'));
        $this->assertSame('2026-11-01', $k->nilai('items', 0, 'kedaluwarsa_terdekat'));

        $this->assertSame(3, $w->nilai('mutasi_hari_ini', 'total'));
        $this->assertEquals(['masuk' => 2, 'keluar' => 1, 'penyesuaian' => 0], array_column($w->nilai('mutasi_hari_ini', 'per_jenis'), 'jumlah', 'jenis'));

        $p = $w->bagian('pengiriman_pemasok');
        $this->assertSame(2, $p->nilai('penerimaan_hari_ini'));
        $this->assertSame(1, $p->nilai('pemasok_hari_ini'));
        $this->assertNull($p->nilai('terjadwal'));
        $this->assertSame(['menunggu_verifikasi' => 0, 'ditolak_bulan_ini' => 0], $p->nilai('pembelian'));
    }

    public function test_relawan_dapur(): void
    {
        $w = $this->widgets($this->relawanA);

        $this->assertSame(2, $w->nilai('menu_target_hari_ini', 'jumlah_jadwal'));
        $this->assertSame(800, $w->nilai('menu_target_hari_ini', 'total_target_porsi'));
        $this->assertSame(['Nasi Ayam Fiktif', 'Bubur Kacang Fiktif'], array_column($w->nilai('menu_target_hari_ini', 'items'), 'menu'));

        $this->assertSame(1, $w->nilai('status_log_produksi', 'sudah_ada_log'));
        $this->assertSame(1, $w->nilai('status_log_produksi', 'belum_ada_log'));
        $this->assertSame(480, collect($w->nilai('status_log_produksi', 'items'))->firstWhere('ada_log', true)['realisasi_porsi']);

        $this->assertSame(1, $w->nilai('checklist_mutu_belum_diisi', 'jumlah'));
        $this->assertSame('Bubur Kacang Fiktif', $w->nilai('checklist_mutu_belum_diisi', 'items', 0, 'menu'));
    }

    public function test_relawan_distribusi(): void
    {
        $res = $this->sebagai($this->relawanDistribusiA)->getJson(self::URL)->assertOk();
        $w = new DataUji($res->json('data.widgets'));

        $this->assertSame(3, $w->nilai('rute_hari_ini', 'jumlah_titik'));
        $this->assertEquals(['diterima' => 1, 'berangkat' => 1, 'menunggu' => 1, 'siap' => 0, 'dibatalkan' => 0], array_column($w->nilai('status_kirim', 'per_status'), 'jumlah', 'status'));
        $this->assertSame(1, $w->nilai('bukti_belum_diunggah', 'jumlah'));
        $this->assertSame('Posyandu Fiktif Dua', $w->nilai('bukti_belum_diunggah', 'items', 0, 'titik_layanan'));
        $this->assertEquals(['bertugas' => 1, 'tersedia' => 1, 'servis' => 0], array_column($w->nilai('armada_pengemudi', 'armada_per_status'), 'jumlah', 'status'));
        $this->assertSame(['id', 'nama'], array_keys($w->nilai('armada_pengemudi', 'pengemudi_aktif', 0)));
        $this->assertSame('Pengemudi Fiktif', $w->nilai('armada_pengemudi', 'pengemudi_aktif', 0, 'nama'));

        $json = $res->getContent();
        $this->assertStringNotContainsString('PIC Fiktif', $json);
        $this->assertStringNotContainsString('SIM-RAHASIA', $json);
        $this->assertStringNotContainsString('081200000001', $json);
    }

    public function test_admin_lintas_sppg_dan_filter_sppg(): void
    {
        $this->siapkanDataAdmin();

        $res = $this->sebagai($this->admin)->getJson(self::URL)->assertOk();
        $w = new DataUji($res->json('data.widgets'));

        $this->assertSame('gabungan', $res->json('data.mode'));
        $op = $w->bagian('operasional_lintas_sppg');
        $this->assertSame(3, $op->nilai('jumlah_sppg'));
        $perSppg = new DataUji(array_column($op->nilai('per_sppg'), null, 'sppg_id'));
        $this->assertSame(800, $perSppg->nilai($this->sppgA, 'target_porsi'));
        $this->assertSame(480, $perSppg->nilai($this->sppgA, 'realisasi_porsi'));
        $this->assertSame(1000, $perSppg->nilai($this->sppgB, 'target_porsi'));
        $this->assertSame(2, $perSppg->nilai($this->sppgB, 'keluhan_kritis'));
        $this->assertSame(0, $perSppg->nilai($this->sppgC, 'target_porsi'));
        $this->assertSame(1800, $op->nilai('total', 'target_porsi'));
        $this->assertSame(3, $op->nilai('total', 'keluhan_kritis'));
        $this->assertSame(3, $op->nilai('total', 'stok_di_bawah_minimum'));

        $peran = new DataUji(array_column($w->nilai('pengguna_aktif_per_peran', 'items'), 'aktif', 'peran'));
        $this->assertSame(1, $peran->nilai('admin'));
        $this->assertSame(2, $peran->nilai('kepala_sppg'));
        $this->assertSame(2, $peran->nilai('investor'));
        $this->assertSame('semua_sppg', $w->nilai('pengguna_aktif_per_peran', 'cakupan'));

        $login = $w->bagian('login_gagal');
        $this->assertSame(2, $login->nilai('hari_ini', 'masuk_gagal'));
        $this->assertSame(1, $login->nilai('hari_ini', 'akun_terkunci'));
        $this->assertSame(1, $login->nilai('tren', 'series', 'masuk_gagal', 5));
        $this->assertSame(2, $login->nilai('tren', 'series', 'masuk_gagal', 6));
        $this->assertSame(4, $login->nilai('total_rentang'));
        $this->assertSame(1, $login->nilai('akun_terkunci_saat_ini'));

        $q = $w->bagian('antrean_job_webhook');
        $this->assertSame(['menunggu_atau_ditunda' => 1, 'sedang_diproses' => 1], $q->nilai('antrean'));
        $this->assertSame(['total' => 2, 'dalam_rentang' => 1], $q->nilai('job_gagal'));
        $this->assertSame(1, $q->nilai('webhook_tersangkut', 'jumlah'));
        $this->assertSame(10, $q->nilai('webhook_tersangkut', 'tertua_menit'));

        $ai = $w->bagian('draf_ai_tertunda');
        $this->assertSame(2, $ai->nilai('menunggu_konfirmasi'));
        $this->assertSame(1, $ai->nilai('kedaluwarsa_belum_dibersihkan'));

        // Filter satu SPPG mempersempit operasional/pengguna/draf, tetapi widget sistem tetap global.
        $res = $this->sebagai($this->admin)->getJson(self::URL.'?sppg_id='.$this->sppgA)->assertOk();
        $w = new DataUji($res->json('data.widgets'));
        $this->assertSame('satu', $res->json('data.mode'));
        $this->assertSame(1, $w->nilai('operasional_lintas_sppg', 'jumlah_sppg'));
        $this->assertSame(800, $w->nilai('operasional_lintas_sppg', 'total', 'target_porsi'));
        $this->assertSame('sppg_terpilih', $w->nilai('pengguna_aktif_per_peran', 'cakupan'));
        $this->assertSame(0, array_column($w->nilai('pengguna_aktif_per_peran', 'items'), 'aktif', 'peran')['admin']);
        $this->assertSame(1, $w->nilai('draf_ai_tertunda', 'menunggu_konfirmasi'));
        $this->assertSame('sistem', $w->nilai('login_gagal', 'cakupan'));
        $this->assertSame(2, $w->nilai('login_gagal', 'hari_ini', 'masuk_gagal'));

        $json = $res->getContent();
        $this->assertStringNotContainsString('rahasia', $json);

        $this->sebagai($this->admin)->getJson(self::URL.'?sppg_id=999999')->assertNotFound();
    }

    public function test_investor_gabungan_dan_per_sppg(): void
    {
        $res = $this->sebagai($this->investorAB)->getJson(self::URL)->assertOk();
        $this->assertSame('gabungan', $res->json('data.mode'));
        $this->assertSame(['SPPG A', 'SPPG B'], array_column($res->json('data.sppg'), 'nama'));
        $this->assertCount(2, $res->json('data.sppg_pilihan'));
        $w = new DataUji($res->json('data.widgets'));

        $porsi = $w->bagian('porsi_hari_ini');
        $this->assertSame(1800, $porsi->nilai('target'));
        $this->assertSame(1380, $porsi->nilai('realisasi'));
        $this->assertSame(1500, $porsi->nilai('didistribusikan'));
        $this->assertSame(1240, $porsi->nilai('diterima'));

        $a = $w->bagian('anggaran');
        $this->assertSame(30_000_000, $a->nilai('anggaran'));
        $this->assertSame(23_000_000, $a->nilai('terpakai'));
        $this->assertSame(76.67, $a->nilai('persen'));
        $this->assertSame(30_000_000, $a->nilai('rencana_anggaran'));
        $this->assertCount(2, $a->nilai('per_sppg'));
        $this->assertSame(['aman', 'peringatan'], array_column($a->nilai('per_sppg'), 'status'));
        $this->assertEquals(90.0, $a->nilai('per_sppg', 1, 'persen'));

        $p = $w->bagian('pengajuan_menunggu');
        $this->assertSame(5, $p->nilai('total'));
        $this->assertSame(['jumlah' => 2, 'nominal' => 1_200_000], $p->nilai('pengeluaran'));
        $this->assertSame(3, $p->nilai('menu', 'jumlah'));
        $this->assertSame([1, 2], array_column($p->nilai('per_sppg'), 'menu'));

        $this->assertSame(5, $w->nilai('stok_kritis', 'total_bahan'));
        $this->assertSame(3, $w->nilai('stok_kritis', 'di_bawah_minimum'));
        $this->assertSame(1, $w->nilai('stok_kritis', 'sudah_kedaluwarsa'));
        $this->assertSame(2, $w->nilai('stok_kritis', 'akan_kedaluwarsa'));

        $this->assertSame(1, $w->nilai('insiden_mutu', 'tidak_layak_hari_ini'));
        $this->assertSame(2, $w->nilai('insiden_mutu', 'tidak_layak_bulan'));
        $this->assertSame(3, $w->nilai('keluhan_kritis', 'kritis_terbuka'));

        $this->assertTrenInvestor($w);

        // Pilih satu SPPG milik sendiri lewat query maupun header.
        foreach ([[self::URL.'?sppg_id='.$this->sppgA, null], [self::URL, $this->sppgA]] as [$url, $header]) {
            $res = $this->sebagai($this->investorAB, $header)->getJson($url)->assertOk();
            $this->assertSame('satu', $res->json('data.mode'));
            $this->assertSame(['SPPG A'], array_column($res->json('data.sppg'), 'nama'));
            $this->assertCount(2, $res->json('data.sppg_pilihan'));
            $this->assertSame(800, $res->json('data.widgets.porsi_hari_ini.target'));
            $this->assertSame(10_000_000, $res->json('data.widgets.anggaran.anggaran'));
            $this->assertNull($res->json('data.widgets.anggaran.per_sppg'));
        }

        $this->assertSame(1000, $this->widgets($this->investorAB, '', $this->sppgB)->nilai('porsi_hari_ini', 'target'));
        $this->assertSame(1000, $this->widgets($this->investorAB, '?sppg_id='.$this->sppgB, $this->sppgA)->nilai('porsi_hari_ini', 'target'));
    }

    public function test_investor_tidak_melihat_modul_tertutup_atau_data_pribadi(): void
    {
        $res = $this->sebagai($this->investorAB)->getJson(self::URL)->assertOk();
        $json = $res->getContent();

        foreach (['distribusi_per_titik', 'kebutuhan_khusus', 'rute_hari_ini', 'menu_hari_ini', 'SDN Fiktif', 'Posyandu', 'Anak Fiktif', 'RAHASIA', 'PIC Fiktif', 'nota-a.jpg', 'Nasi Ayam Fiktif'] as $terlarang) {
            $this->assertStringNotContainsString($terlarang, $json, $terlarang);
        }
    }

    private function assertWidgetKeuanganKepala(DataUji $w): void
    {
        $anggaran = $w->bagian('anggaran');
        $this->assertSame(10_000_000, $anggaran->nilai('anggaran'));
        $this->assertSame(5_000_000, $anggaran->nilai('terpakai'));
        $this->assertSame(5_000_000, $anggaran->nilai('sisa'));
        $this->assertEquals(50.0, $anggaran->nilai('persen'));
        $this->assertSame('aman', $anggaran->nilai('status'));
        $this->assertFalse($anggaran->nilai('penanda', 'mencapai_ambang'));
        $this->assertSame(['jumlah' => 1, 'nominal' => 500_000], $anggaran->nilai('menunggu_persetujuan'));
        $this->assertNull($anggaran->nilai('per_sppg'));
        $this->assertSame(self::BULAN, $anggaran->nilai('periode', 'bulan'));

        $this->assertSame(3, $w->nilai('bukti_nota', 'pengeluaran_dihitung'));
        $this->assertSame(['jumlah' => 2, 'nominal' => 1_500_000], $w->nilai('bukti_nota', 'bukti_belum_ada'));
        $this->assertSame(66.67, $w->nilai('bukti_nota', 'persen_bukti_belum_ada'));

        $this->assertSame(2, $w->nilai('pengajuan_menunggu_investor', 'total'));
        $this->assertSame(['jumlah' => 1, 'nominal' => 500_000], $w->nilai('pengajuan_menunggu_investor', 'pengeluaran'));

        $rekap = $w->bagian('rekap_harian');
        $this->assertTrue($rekap->nilai('sudah_disusun'));
        $this->assertSame('menunggu', $rekap->nilai('status_kirim'));
        $this->assertSame('17:00', $rekap->nilai('jam_kirim'));
        $this->assertFalse($rekap->nilai('sudah_lewat_jam_kirim'));
    }

    private function siapkanDataAdmin(): void
    {
        $this->ins('audit_logs', ['event' => 'auth.masuk_gagal', 'auditable_type' => 'App\\Models\\User', 'auditable_id' => $this->kepalaA->id]);
        $this->ins('audit_logs', ['event' => 'auth.masuk_gagal', 'auditable_type' => 'App\\Models\\User', 'auditable_id' => $this->kepalaA->id]);
        $this->ins('audit_logs', ['event' => 'auth.masuk_gagal', 'auditable_type' => 'App\\Models\\User', 'auditable_id' => $this->kepalaB->id, 'created_at' => '2026-11-01 08:00:00']);
        $this->ins('audit_logs', ['event' => 'auth.akun_terkunci', 'auditable_type' => 'App\\Models\\User', 'auditable_id' => $this->kepalaB->id]);
        $this->ins('audit_logs', ['event' => 'auth.logout', 'auditable_type' => 'App\\Models\\User', 'auditable_id' => $this->kepalaB->id]);
        DB::table('users')->where('id', $this->kepalaB->id)->update(['locked_until' => now()->addMinutes(10)]);

        $this->ins('jobs', ['queue' => 'default', 'payload' => '{"rahasia":"x"}', 'attempts' => 0, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);
        $this->ins('jobs', ['queue' => 'default', 'payload' => '{}', 'attempts' => 1, 'reserved_at' => now()->timestamp, 'available_at' => now()->timestamp, 'created_at' => now()->timestamp]);
        DB::table('failed_jobs')->insert(['uuid' => 'u-1', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()]);
        DB::table('failed_jobs')->insert(['uuid' => 'u-2', 'connection' => 'database', 'queue' => 'default', 'payload' => '{}', 'exception' => 'x', 'failed_at' => now()->subDays(20)]);
        $this->ins('telegram_updates', ['update_id' => 1, 'payload' => '{"pesan":"rahasia"}', 'created_at' => now()->subMinutes(10)->toDateTimeString()]);
        $this->ins('telegram_updates', ['update_id' => 2, 'payload' => '{}', 'processed_at' => now()->toDateTimeString(), 'created_at' => now()->subMinutes(10)->toDateTimeString()]);
        $this->ins('telegram_updates', ['update_id' => 3, 'payload' => '{}', 'created_at' => now()->toDateTimeString()]);

        foreach ([['ai-1', $this->sppgA, 30], ['ai-2', $this->sppgB, 30], ['ai-3', $this->sppgA, -30]] as [$uuid, $sppg, $menit]) {
            $this->ins('ai_drafts', [
                'uuid' => $uuid, 'sppg_id' => $sppg, 'user_id' => $this->kepalaA->id, 'module' => 'keluhan', 'action' => 'create',
                'payload' => '{"rahasia":"isi draf"}', 'status' => 'pending', 'expires_at' => now()->addMinutes($menit)->toDateTimeString(),
            ]);
        }
    }

    private function assertTrenInvestor(DataUji $w): void
    {
        $tren = $w->bagian('tren');
        $this->assertSame(1800, $tren->nilai('series', 'porsi_target', 6));
        $this->assertSame(1380 + 0, $tren->nilai('series', 'porsi_realisasi', 6));
        $this->assertSame(190, $tren->nilai('series', 'porsi_realisasi', 5));
        $this->assertSame(23_000_000, $tren->nilai('series', 'pengeluaran', 6));
        $this->assertSame(5, $tren->nilai('series', 'keluhan_masuk', 6));
        $this->assertSame(1, $tren->nilai('series', 'mutu_tidak_layak', 5));
    }
}
