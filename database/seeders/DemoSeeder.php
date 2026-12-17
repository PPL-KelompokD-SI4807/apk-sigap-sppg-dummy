<?php

namespace Database\Seeders;

use App\Enums\HasilMutu;
use App\Enums\JenisPemasok;
use App\Enums\JenisTitikLayanan;
use App\Enums\KategoriBahan;
use App\Enums\KategoriKeluhan;
use App\Enums\KategoriPengeluaran;
use App\Enums\KelompokSasaran;
use App\Enums\PrioritasKeluhan;
use App\Enums\RelawanUnit;
use App\Enums\Role;
use App\Enums\StatusJadwalDistribusi;
use App\Enums\StatusJadwalProduksi;
use App\Enums\StatusKeluhan;
use App\Enums\StatusKirim;
use App\Enums\StatusPembelianBahan;
use App\Enums\StatusPengajuanPengeluaran;
use App\Enums\StatusPersetujuanPengeluaran;
use App\Enums\SumberKeluhan;
use App\Models\Armada;
use App\Models\BahanBaku;
use App\Models\BuktiDistribusi;
use App\Models\FeedbackKeluhan;
use App\Models\HargaPemasok;
use App\Models\JadwalDistribusi;
use App\Models\JadwalProduksi;
use App\Models\LogProduksi;
use App\Models\Menu;
use App\Models\MutasiStok;
use App\Models\NotifikasiPerjalanan;
use App\Models\Pemasok;
use App\Models\PembelianBahan;
use App\Models\PemeriksaanMutu;
use App\Models\PencairanDana;
use App\Models\PenerimaManfaat;
use App\Models\PengajuanMenu;
use App\Models\Pengeluaran;
use App\Models\Pengemudi;
use App\Models\PersetujuanPengeluaran;
use App\Models\RekapHarian;
use App\Models\Sppg;
use App\Models\StandarGizi;
use App\Models\TitikLayanan;
use App\Models\User;
use App\Services\Persetujuan\BiayaMenuService;
use Carbon\CarbonInterface;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

/**
 * Data demo fiktif dan koheren untuk 2 SPPG. TIDAK memuat NIK; semua nama berakhiran "(Demo)"
 * dan nomor telepon berpola 0812-0000-xxxx.
 *
 * Idempotent: SPPG yang kodenya sudah ada dilewati (seluruh data satu SPPG dibuat dalam satu transaksi).
 * Hanya untuk local/testing (lihat DatabaseSeeder).
 */
class DemoSeeder extends Seeder
{
    public function run(): void
    {
        $this->adminLintasSppg();

        foreach ($this->profil() as $indeks => $profil) {
            if (Sppg::where('kode', $profil['kode'])->exists()) {
                continue;
            }

            DB::transaction(fn () => $this->buatSppg($indeks + 1, $profil));
        }

        DB::transaction(fn () => $this->investorDemo());
    }

    /**
     * R-06a: investor fiktif. "Investor Satu" memiliki SPPG-DEMO-01 dan -02; "Investor Dua" hanya
     * memiliki SPPG-DEMO-03 (SPPG ringkas tanpa data operasional) untuk uji akses lintas investor.
     * Investor selalu sppg_id null; kepemilikan hanya lewat pivot investor_sppg.
     */
    private function investorDemo(): void
    {
        $ketiga = Sppg::firstOrCreate(['kode' => 'SPPG-DEMO-03'], [
            'nama' => 'SPPG Anggrek Demo',
            'alamat' => 'Jl. Uji Coba No. 3, Kota Contoh',
            'mitra_yayasan' => 'Yayasan Contoh Lestari',
            'telepon' => '0812-0000-0300',
            'kapasitas_porsi_harian' => 1000,
            'status_operasional' => 'aktif',
        ]);

        $milik = [
            [9_000_000_901, 'investor_satu_demo', 'Investor Satu (Demo)', '0812-0000-0901', ['SPPG-DEMO-01', 'SPPG-DEMO-02']],
            [9_000_000_902, 'investor_dua_demo', 'Investor Dua (Demo)', '0812-0000-0902', [$ketiga->kode]],
        ];

        foreach ($milik as [$telegramId, $username, $nama, $telepon, $kode]) {
            $investor = User::withoutGlobalScopes()->where('telegram_id', $telegramId)->first()
                ?? User::factory()->role(Role::Investor)->create([
                    'sppg_id' => null,
                    'telegram_id' => $telegramId,
                    'telegram_username' => $username,
                    'name' => $nama,
                    'phone' => $telepon,
                ]);

            $investor->sppgDimiliki()->syncWithoutDetaching(Sppg::whereIn('kode', $kode)->pluck('id')->all());
        }
    }

    /** @return list<array<string, mixed>> */
    private function profil(): array
    {
        return [
            [
                'kode' => 'SPPG-DEMO-01',
                'nama' => 'SPPG Melati Demo',
                'alamat' => 'Jl. Contoh Raya No. 1, Kota Contoh',
                'yayasan' => 'Yayasan Demo Sejahtera',
                'kapasitas' => 2000,
                'sasaran' => [300, 250, 400, 200],
                'pencairan' => ['nominal' => 100_000_000, 'persen' => 80],
                'mutu_hari_ini' => HasilMutu::Layak,
            ],
            [
                'kode' => 'SPPG-DEMO-02',
                'nama' => 'SPPG Kenanga Demo',
                'alamat' => 'Jl. Percobaan No. 2, Kabupaten Contoh',
                'yayasan' => 'Yayasan Fiktif Mandiri',
                'kapasitas' => 1500,
                'sasaran' => [200, 350, 150, 300],
                'pencairan' => ['nominal' => 50_000_000, 'persen' => 100],
                'mutu_hari_ini' => HasilMutu::TidakLayak,
            ],
        ];
    }

    private function adminLintasSppg(): void
    {
        if (User::withoutGlobalScopes()->where('telegram_id', 9_000_000_001)->exists()) {
            return;
        }

        User::factory()->admin()->create([
            'telegram_id' => 9_000_000_001,
            'telegram_username' => 'admin_demo',
            'name' => 'Admin Pusat (Demo)',
            'phone' => '0812-0000-0001',
        ]);
    }

    /** @param  array<string, mixed>  $p */
    private function buatSppg(int $nomor, array $p): void
    {
        $sppg = Sppg::create([
            'kode' => $p['kode'],
            'nama' => $p['nama'],
            'alamat' => $p['alamat'],
            'mitra_yayasan' => $p['yayasan'],
            'telepon' => sprintf('0812-0000-%02d00', $nomor),
            'kapasitas_porsi_harian' => $p['kapasitas'],
            'status_operasional' => 'aktif',
        ]);

        $users = $this->buatPengguna($sppg, $nomor);
        $titik = $this->buatTitikLayanan($sppg, $p['sasaran'], $users);
        $this->buatPenerima($sppg, $titik);
        $pemasoks = $this->buatPemasok($sppg);
        $bahan = $this->buatBahanDanStok($sppg, $pemasoks, $users['staf_gudang']);
        $this->buatStandarGizi($sppg);
        $menus = $this->buatMenu($sppg, $bahan);
        $this->buatHargaDanPengajuan($sppg, $pemasoks, $bahan, $users);
        [$armadas, $pengemudis] = $this->buatArmada($sppg);
        $this->buatOperasional([
            'sppg' => $sppg, 'profil' => $p, 'users' => $users, 'titik' => $titik,
            'menus' => $menus, 'armadas' => $armadas, 'pengemudis' => $pengemudis,
        ]);
        $this->buatKeuangan($sppg, $p['pencairan'], $users['akuntan'], $pemasoks);
        $this->buatPembelianDanPersetujuan($sppg, $users, $bahan);
    }

    /**
     * @return array<string, User>
     */
    private function buatPengguna(Sppg $sppg, int $nomor): array
    {
        $dasar = 9_000_000_000 + $nomor * 100;
        $definisi = [
            'admin' => ['Admin SPPG', Role::Admin, null],
            'kepala_sppg' => ['Kepala SPPG', Role::KepalaSppg, null],
            'ahli_gizi' => ['Ahli Gizi', Role::AhliGizi, null],
            'akuntan' => ['Akuntan', Role::Akuntan, null],
            'staf_gudang' => ['Staf Gudang', Role::StafGudang, null],
            'relawan_dapur' => ['Relawan Dapur', Role::Relawan, RelawanUnit::Dapur],
            'relawan_distribusi' => ['Relawan Distribusi', Role::Relawan, RelawanUnit::Distribusi],
        ];

        $users = [];
        $urut = 1;
        foreach ($definisi as $kunci => [$label, $role, $unit]) {
            $users[$kunci] = User::factory()->role($role, $unit)->create([
                'sppg_id' => $sppg->id,
                'telegram_id' => $dasar + $urut,
                'telegram_username' => "demo_{$kunci}_{$nomor}",
                'name' => "{$label} {$nomor} (Demo)",
                'phone' => sprintf('0812-0000-%d%02d', $nomor, $urut),
            ]);
            $urut++;
        }

        return $users;
    }

    /**
     * @param  list<int>  $sasaran
     * @param  array<string, User>  $users
     * @return list<TitikLayanan>
     */
    private function buatTitikLayanan(Sppg $sppg, array $sasaran, array $users): array
    {
        $daftar = [
            ['SDN Contoh 1', JenisTitikLayanan::Sekolah, 1.5],
            ['SDN Contoh 2', JenisTitikLayanan::Sekolah, 3.2],
            ['PAUD Tunas Demo', JenisTitikLayanan::Paud, 4.0],
            ['Posyandu Melati Demo', JenisTitikLayanan::Posyandu, 2.4],
        ];

        $titik = [];
        foreach ($daftar as $i => [$nama, $jenis, $jarak]) {
            $titik[] = TitikLayanan::factory()->create([
                'sppg_id' => $sppg->id,
                'nama' => $nama,
                'jenis' => $jenis,
                'alamat' => 'Jl. Demo No. '.($i + 1).', Kota Contoh',
                'jarak_km' => $jarak,
                'jumlah_sasaran' => $sasaran[$i],
                'pic_nama' => 'PIC '.($i + 1).' (Demo)',
                'pic_telepon' => sprintf('0812-0000-9%03d', ($sppg->id * 10) + $i),
                // PIC pertama sudah menghubungkan Telegram; sisanya belum (uji pengalihan ke Kepala SPPG).
                'pic_telegram_chat_id' => $i === 0 ? 9_100_000_000 + $sppg->id : null,
            ]);
        }

        return $titik;
    }

    /** @param  list<TitikLayanan>  $titik */
    private function buatPenerima(Sppg $sppg, array $titik): void
    {
        foreach ($titik as $layanan) {
            $kelompok = match ($layanan->jenis) {
                JenisTitikLayanan::Paud => KelompokSasaran::Balita,
                JenisTitikLayanan::Posyandu => KelompokSasaran::IbuHamil,
                default => KelompokSasaran::Siswa,
            };

            PenerimaManfaat::factory()->count(5)->create([
                'sppg_id' => $sppg->id,
                'titik_layanan_id' => $layanan->id,
                'kelompok_sasaran' => $kelompok,
            ]);
        }
    }

    /** @return list<Pemasok> */
    private function buatPemasok(Sppg $sppg): array
    {
        $daftar = [
            ['Kelompok Tani Subur (Demo)', JenisPemasok::Petani, 'Sayur dan buah'],
            ['Peternakan Ayam Makmur (Demo)', JenisPemasok::Peternak, 'Ayam dan telur'],
            ['Nelayan Bahari (Demo)', JenisPemasok::Nelayan, 'Ikan'],
            ['UMKM Tahu Tempe Sari (Demo)', JenisPemasok::Umkm, 'Tahu dan tempe'],
            ['Koperasi Desa Sejahtera (Demo)', JenisPemasok::Koperasi, 'Beras dan minyak goreng'],
        ];

        return array_map(fn ($dataPemasok, $i) => Pemasok::factory()->create([
            'sppg_id' => $sppg->id,
            'nama' => $dataPemasok[0],
            'jenis' => $dataPemasok[1],
            'jenis_bahan' => $dataPemasok[2],
            'kontak' => sprintf('0812-0000-8%03d', ($sppg->id * 10) + $i),
        ]), $daftar, array_keys($daftar));
    }

    /**
     * @param  list<Pemasok>  $pemasoks
     * @return array<string, BahanBaku>
     */
    private function buatBahanDanStok(Sppg $sppg, array $pemasoks, User $stafGudang): array
    {
        // nama => [kategori, satuan, masuk, keluar, minimum, indeks pemasok, hari kedaluwarsa]
        $daftar = [
            'Beras' => [KategoriBahan::Karbohidrat, 'kg', 600, 120, 100, 0, 180],
            'Ayam' => [KategoriBahan::ProteinHewani, 'kg', 150, 60, 40, 1, 20],
            'Telur' => [KategoriBahan::ProteinHewani, 'kg', 80, 30, 20, 1, 12],
            'Ikan Lele' => [KategoriBahan::ProteinHewani, 'kg', 100, 85, 30, 2, 2],
            'Tahu' => [KategoriBahan::ProteinNabati, 'kg', 60, 20, 15, 3, 3],
            'Tempe' => [KategoriBahan::ProteinNabati, 'kg', 60, 20, 15, 3, 4],
            'Bayam' => [KategoriBahan::Sayur, 'kg', 50, 15, 10, 0, 5],
            'Wortel' => [KategoriBahan::Sayur, 'kg', 70, 20, 10, 0, 14],
            'Pisang' => [KategoriBahan::Buah, 'kg', 90, 30, 20, 0, 6],
            'Minyak Goreng' => [KategoriBahan::Lainnya, 'liter', 80, 70, 25, 1, 120],
        ];

        $bahan = [];
        foreach ($daftar as $nama => $rincian) {
            $bahan[$nama] = $this->buatSatuBahan($sppg, $pemasoks, $stafGudang, $nama, $rincian);
        }

        return $bahan;
    }

    /**
     * Satu bahan baku beserta mutasi masuk/keluarnya; stok akhir = saldo mutasi.
     *
     * @param  list<Pemasok>  $pemasoks
     * @param  array{0: KategoriBahan, 1: string, 2: int, 3: int, 4: int, 5: int, 6: int}  $rincian
     *                                                                                               [kategori, satuan, masuk, keluar, minimum, indeks pemasok, hari kedaluwarsa]
     */
    private function buatSatuBahan(Sppg $sppg, array $pemasoks, User $stafGudang, string $nama, array $rincian): BahanBaku
    {
        [$kategori, $satuan, $masuk, $keluar, $min, $idx, $hari] = $rincian;

        $b = BahanBaku::factory()->create([
            'sppg_id' => $sppg->id,
            'pemasok_id' => $pemasoks[$idx]->id,
            'nama' => $nama,
            'kode' => 'BB-'.$sppg->id.'-'.strtoupper(substr(md5($nama), 0, 4)),
            'kategori' => $kategori,
            'satuan' => $satuan,
            'stok' => 0,
            'stok_minimum' => $min,
            'kedaluwarsa_terdekat' => now()->addDays($hari)->toDateString(),
        ]);

        MutasiStok::factory()->masuk()->create([
            'sppg_id' => $sppg->id,
            'bahan_baku_id' => $b->id,
            'pemasok_id' => $pemasoks[$idx]->id,
            'dicatat_oleh' => $stafGudang->id,
            'jumlah' => $masuk,
            'tanggal_mutasi' => now()->subDays(5)->toDateString(),
            'tanggal_kedaluwarsa' => now()->addDays($hari)->toDateString(),
        ]);
        MutasiStok::factory()->keluar()->create([
            'sppg_id' => $sppg->id,
            'bahan_baku_id' => $b->id,
            'dicatat_oleh' => $stafGudang->id,
            'jumlah' => $keluar,
            'tanggal_mutasi' => now()->subDays(2)->toDateString(),
            'catatan' => 'Pemakaian dapur',
        ]);

        // Stok = saldo mutasi (masuk - keluar), sesuai aturan StockService.
        $b->forceFill(['stok' => $masuk - $keluar])->save();

        return $b;
    }

    private function buatStandarGizi(Sppg $sppg): void
    {
        $rentang = [
            [KelompokSasaran::Siswa, [550, 700], [18, 28], [15, 25], [80, 100], [6, 12]],
            [KelompokSasaran::Balita, [300, 450], [8, 15], [10, 18], [45, 65], [3, 7]],
            [KelompokSasaran::IbuHamil, [600, 800], [22, 32], [18, 28], [85, 110], [8, 14]],
        ];

        foreach ($rentang as [$kelompok, $energi, $protein, $lemak, $karbohidrat, $serat]) {
            StandarGizi::factory()->create([
                'sppg_id' => $sppg->id,
                'kelompok_sasaran' => $kelompok,
                'energi_min' => $energi[0], 'energi_max' => $energi[1],
                'protein_min' => $protein[0], 'protein_max' => $protein[1],
                'lemak_min' => $lemak[0], 'lemak_max' => $lemak[1],
                'karbohidrat_min' => $karbohidrat[0], 'karbohidrat_max' => $karbohidrat[1],
                'serat_min' => $serat[0], 'serat_max' => $serat[1],
            ]);
        }
    }

    /**
     * @param  array<string, BahanBaku>  $bahan
     * @return list<Menu>
     */
    private function buatMenu(Sppg $sppg, array $bahan): array
    {
        // [nama, gizi per porsi, komposisi nama bahan => gram/porsi]
        $daftar = [
            ['Nasi, Ayam Goreng, Tumis Bayam, Pisang', ['energi' => 640, 'protein' => 24, 'lemak' => 19, 'karbo' => 92, 'serat' => 9], ['Beras' => 90, 'Ayam' => 60, 'Bayam' => 40, 'Pisang' => 50, 'Minyak Goreng' => 8]],
            ['Nasi, Ikan Lele Goreng, Sup Wortel, Tempe', ['energi' => 610, 'protein' => 26, 'lemak' => 18, 'karbo' => 88, 'serat' => 8], ['Beras' => 90, 'Ikan Lele' => 60, 'Wortel' => 45, 'Tempe' => 30, 'Minyak Goreng' => 8]],
            ['Nasi, Telur Balado, Capcay, Tahu', ['energi' => 600, 'protein' => 22, 'lemak' => 20, 'karbo' => 90, 'serat' => 10], ['Beras' => 90, 'Telur' => 55, 'Wortel' => 30, 'Bayam' => 30, 'Tahu' => 40]],
            ['Nasi, Ayam Kecap, Orek Tempe, Pisang', ['energi' => 650, 'protein' => 25, 'lemak' => 20, 'karbo' => 94, 'serat' => 8], ['Beras' => 90, 'Ayam' => 60, 'Tempe' => 35, 'Pisang' => 50]],
            // Sengaja di luar rentang standar (energi rendah) untuk menampilkan peringatan gizi.
            ['Nasi, Tahu Kukus, Lalapan', ['energi' => 480, 'protein' => 14, 'lemak' => 9, 'karbo' => 80, 'serat' => 5], ['Beras' => 80, 'Tahu' => 50, 'Bayam' => 30]],
        ];

        $menus = [];
        foreach ($daftar as $i => [$nama, $gizi, $komposisi]) {
            $menu = Menu::factory()->gizi($gizi)->create([
                'sppg_id' => $sppg->id,
                'nama_menu' => $nama,
                'kelompok_sasaran' => KelompokSasaran::Siswa,
                'tanggal_sajian' => now()->addDays($i - 3)->toDateString(),
                'siklus' => 'Siklus 1',
            ]);

            foreach ($komposisi as $namaBahan => $gram) {
                $menu->bahanBakus()->attach($bahan[$namaBahan]->id, ['gram_per_porsi' => $gram]);
            }
            $menus[] = $menu;
        }

        return $menus;
    }

    /**
     * R-06b-1: riwayat harga pemasok (termasuk koperasi) dan satu menu draf yang diajukan ke investor.
     * Pemasok utama bahan diutamakan; koperasi menyediakan harga beras dan minyak (lebih murah, entri terbaru).
     *
     * @param  list<Pemasok>  $pemasoks
     * @param  array<string, BahanBaku>  $bahan
     * @param  array<string, User>  $users
     */
    private function buatHargaDanPengajuan(Sppg $sppg, array $pemasoks, array $bahan, array $users): void
    {
        $harga = [
            'Beras' => 13000, 'Ayam' => 38000, 'Telur' => 28000, 'Ikan Lele' => 32000, 'Tahu' => 12000,
            'Tempe' => 14000, 'Bayam' => 9000, 'Wortel' => 11000, 'Pisang' => 15000, 'Minyak Goreng' => 18000,
        ];

        foreach ($bahan as $nama => $b) {
            HargaPemasok::factory()->create([
                'sppg_id' => $sppg->id,
                'pemasok_id' => $b->pemasok_id,
                'bahan_baku_id' => $b->id,
                'harga' => $harga[$nama],
                'berlaku_mulai' => now()->subDays(20)->toDateString(),
                'dicatat_oleh' => $users['staf_gudang']->id,
            ]);
        }

        $koperasi = end($pemasoks);
        foreach (['Beras' => 12500, 'Minyak Goreng' => 17500] as $nama => $nilai) {
            HargaPemasok::factory()->create([
                'sppg_id' => $sppg->id,
                'pemasok_id' => $koperasi->id,
                'bahan_baku_id' => $bahan[$nama]->id,
                'harga' => $nilai,
                'berlaku_mulai' => now()->subDays(3)->toDateString(),
                'catatan' => 'Harga koperasi (contoh)',
                'dicatat_oleh' => $users['staf_gudang']->id,
            ]);
        }

        $this->buatPengajuanMenuDemo($sppg, $bahan, $users);
    }

    /** @return array{0: list<Armada>, 1: list<Pengemudi>} */
    private function buatArmada(Sppg $sppg): array
    {
        $armadas = [
            Armada::factory()->create(['sppg_id' => $sppg->id, 'plat_nomor' => "B 1{$sppg->id}01 DMO", 'jenis' => 'Mobil Boks', 'kapasitas_box' => 800]),
            Armada::factory()->create(['sppg_id' => $sppg->id, 'plat_nomor' => "B 1{$sppg->id}02 DMO", 'jenis' => 'Pickup', 'kapasitas_box' => 500]),
            Armada::factory()->servis()->create(['sppg_id' => $sppg->id, 'plat_nomor' => "B 1{$sppg->id}03 DMO", 'jenis' => 'Van', 'kapasitas_box' => 400]),
        ];

        $pengemudis = [];
        foreach (['Pengemudi Satu', 'Pengemudi Dua', 'Pengemudi Tiga'] as $i => $nama) {
            $pengemudis[] = Pengemudi::factory()->create([
                'sppg_id' => $sppg->id,
                'nama' => "{$nama} (Demo)",
                'no_hp' => sprintf('0812-0000-7%03d', ($sppg->id * 10) + $i),
            ]);
        }

        return [$armadas, $pengemudis];
    }

    /**
     * Operasional 7 hari (3 lampau, hari ini, 3 mendatang): jadwal produksi, log, mutu,
     * distribusi per titik layanan, bukti, notifikasi, rekap harian, dan keluhan contoh.
     *
     * @param  array{sppg: Sppg, profil: array<string, mixed>, users: array<string, User>, titik: list<TitikLayanan>, menus: list<Menu>, armadas: list<Armada>, pengemudis: list<Pengemudi>}  $konteks
     */
    private function buatOperasional(array $konteks): void
    {
        $profil = $konteks['profil'];
        $totalSasaran = array_sum($profil['sasaran']);
        $hariIni = now()->startOfDay();
        $jadwalHariIni = null;
        $distribusiKemarin = null;

        for ($offset = -3; $offset <= 3; $offset++) {
            $tanggal = $hariIni->copy()->addDays($offset);
            [$jadwal, $status] = $this->jadwalProduksiHarian($konteks, $offset, $tanggal, $totalSasaran);

            $distribusiKemarin ??= $this->distribusiHarian($konteks, $jadwal, [
                'tanggal' => $tanggal, 'offset' => $offset, 'status' => $status,
            ]);

            if ($offset === 0) {
                $jadwalHariIni = $jadwal;
            }

            if ($offset < 0) {
                $this->rekapHarian($konteks, $tanggal, $totalSasaran);
            }
        }

        $this->buatKeluhan(
            ['sppg' => $konteks['sppg'], 'users' => $konteks['users'], 'titik' => $konteks['titik']],
            $jadwalHariIni,
            $distribusiKemarin?->jadwalProduksi,
        );
    }

    /**
     * Jadwal produksi satu hari beserta log dan pemeriksaan mutunya (hari lampau dan hari ini).
     *
     * @param  array<string, mixed>  $konteks
     * @return array{0: JadwalProduksi, 1: StatusJadwalDistribusi} jadwal dan status distribusi hari itu
     */
    private function jadwalProduksiHarian(array $konteks, int $offset, CarbonInterface $tanggal, int $totalSasaran): array
    {
        ['sppg' => $sppg, 'users' => $users, 'menus' => $menus, 'profil' => $profil] = $konteks;
        $lampau = $offset < 0;
        $hariIniFlag = $offset === 0;

        $jadwal = JadwalProduksi::factory()->create([
            'sppg_id' => $sppg->id,
            'menu_id' => $menus[($offset + 3) % 4]->id,
            'dibuat_oleh' => $users['kepala_sppg']->id,
            'tanggal_produksi' => $tanggal->toDateString(),
            'jam_mulai_masak' => '03:00:00',
            'target_porsi' => $totalSasaran,
            'status' => $lampau ? StatusJadwalProduksi::Selesai : ($hariIniFlag ? StatusJadwalProduksi::Dimasak : StatusJadwalProduksi::Direncanakan),
        ]);

        $hasilMutu = null;
        if ($lampau || $hariIniFlag) {
            LogProduksi::factory()->create([
                'sppg_id' => $sppg->id,
                'jadwal_produksi_id' => $jadwal->id,
                'dicatat_oleh' => $users['relawan_dapur']->id,
                'realisasi_porsi' => $lampau ? $totalSasaran - 10 : $totalSasaran,
                'sisa_makanan_kg' => $lampau ? 3.5 : 0,
                'jam_selesai' => $lampau ? '08:15:00' : null,
                'kendala' => $lampau && $offset === -2 ? 'Gas elpiji hampir habis, ganti tabung saat memasak' : null,
            ]);

            $hasilMutu = $hariIniFlag ? $profil['mutu_hari_ini'] : HasilMutu::Layak;
            $this->catatMutu($jadwal, $users['ahli_gizi'], $tanggal, $hasilMutu);
        }

        $status = match (true) {
            $lampau => StatusJadwalDistribusi::Diterima,
            $hariIniFlag && $hasilMutu === HasilMutu::Layak => StatusJadwalDistribusi::Siap,
            default => StatusJadwalDistribusi::Menunggu,
        };

        return [$jadwal, $status];
    }

    /**
     * Distribusi satu hari ke semua titik layanan, beserta bukti serah terima (hari lampau)
     * dan notifikasi perjalanan untuk dua titik pertama yang sudah berangkat.
     *
     * @param  array<string, mixed>  $konteks
     * @param  array{tanggal: CarbonInterface, offset: int, status: StatusJadwalDistribusi}  $hari
     * @return JadwalDistribusi|null distribusi kemarin titik pertama (untuk keluhan contoh)
     */
    private function distribusiHarian(array $konteks, JadwalProduksi $jadwal, array $hari): ?JadwalDistribusi
    {
        ['sppg' => $sppg, 'users' => $users, 'titik' => $titik, 'armadas' => $armadas,
            'pengemudis' => $pengemudis, 'profil' => $profil] = $konteks;
        $tanggal = $hari['tanggal'];
        $kemarin = null;

        foreach ($titik as $i => $layanan) {
            $dist = JadwalDistribusi::factory()->create([
                'sppg_id' => $sppg->id,
                'jadwal_produksi_id' => $jadwal->id,
                'titik_layanan_id' => $layanan->id,
                'armada_id' => $armadas[$i % 2]->id,
                'pengemudi_id' => $pengemudis[$i % 2]->id,
                'petugas_id' => $users['relawan_distribusi']->id,
                'tanggal_distribusi' => $tanggal->toDateString(),
                'jam_berangkat' => '09:00:00',
                'jam_rencana_tiba' => sprintf('09:%02d:00', 20 + $i * 10),
                'jumlah_porsi' => $profil['sasaran'][$i],
                'status' => $hari['status'],
            ]);

            if ($hari['offset'] < 0) {
                $this->buktiDistribusi($konteks, $dist, $layanan, ['tanggal' => $tanggal, 'offset' => $hari['offset'], 'indeks' => $i]);
            }

            if ($hari['status'] !== StatusJadwalDistribusi::Menunggu && $i < 2) {
                $this->buatNotifikasi(
                    ['sppg' => $sppg, 'pemicu' => $users['relawan_distribusi'], 'tanggal' => $tanggal],
                    $dist, $layanan, $i,
                );
            }

            if ($hari['offset'] === -1 && $i === 0) {
                $kemarin = $dist;
            }
        }

        return $kemarin;
    }

    /**
     * Bukti serah terima distribusi hari lampau (satu pengiriman terlambat sebagai contoh).
     *
     * @param  array<string, mixed>  $konteks
     * @param  array{tanggal: CarbonInterface, offset: int, indeks: int}  $hari
     */
    private function buktiDistribusi(array $konteks, JadwalDistribusi $dist, TitikLayanan $layanan, array $hari): void
    {
        ['sppg' => $sppg, 'users' => $users, 'profil' => $profil] = $konteks;
        $tanggal = $hari['tanggal'];
        $i = $hari['indeks'];
        $terlambat = $hari['offset'] === -3 && $i === 3;

        BuktiDistribusi::factory()->create([
            'sppg_id' => $sppg->id,
            'jadwal_distribusi_id' => $dist->id,
            'dicatat_oleh' => $users['relawan_distribusi']->id,
            'waktu_berangkat' => $tanggal->copy()->setTime(9, 0),
            'waktu_tiba' => $tanggal->copy()->setTime(9, 20 + $i * 10)->addMinutes($terlambat ? 70 : 0),
            'waktu_ambil_foto' => $tanggal->copy()->setTime(9, 25 + $i * 10),
            'porsi_diterima' => $profil['sasaran'][$i],
            'nama_pic' => $layanan->pic_nama,
            'no_berita_acara' => sprintf('BA-%d-%s-%d', $sppg->id, $tanggal->format('md'), $i + 1),
            'terlambat' => $terlambat,
            'menit_keterlambatan' => $terlambat ? 70 : null,
        ]);
    }

    /**
     * Rekap harian terkirim untuk satu hari lampau.
     *
     * @param  array<string, mixed>  $konteks
     */
    private function rekapHarian(array $konteks, CarbonInterface $tanggal, int $totalSasaran): void
    {
        ['sppg' => $sppg, 'titik' => $titik, 'profil' => $profil] = $konteks;

        RekapHarian::factory()->create([
            'sppg_id' => $sppg->id,
            'tanggal' => $tanggal->toDateString(),
            'dikirim_pada' => $tanggal->copy()->setTime(17, 0),
            'status_kirim' => StatusKirim::Terkirim,
            'ringkasan' => [
                'target_porsi' => $totalSasaran,
                'realisasi_porsi' => $totalSasaran - 10,
                'mutu' => 'layak',
                'distribusi_selesai' => count($titik),
                'distribusi_total' => count($titik),
                'keluhan_terbuka' => 0,
                'serapan_anggaran_persen' => $profil['pencairan']['persen'],
                'sisa_makanan_kg' => 3.5,
            ],
        ]);
    }

    private function catatMutu(JadwalProduksi $jadwal, User $pemeriksa, CarbonInterface $tanggal, HasilMutu $hasilMutu): void
    {
        PemeriksaanMutu::factory()->create([
            'sppg_id' => $jadwal->sppg_id,
            'jadwal_produksi_id' => $jadwal->id,
            'pemeriksa_id' => $pemeriksa->id,
            'waktu_pemeriksaan' => $tanggal->copy()->setTime(8, 30),
            'hasil' => $hasilMutu,
            ...($hasilMutu === HasilMutu::TidakLayak ? [
                'suhu_makanan_c' => 45.0,
                'aroma_baik' => false,
                'organoleptik_baik' => false,
                'catatan_organoleptik' => 'Aroma kurang segar (data demo)',
                'tindakan_korektif' => 'Masak ulang lauk dan periksa ulang',
            ] : []),
        ]);
    }

    /** @param array{sppg: Sppg, pemicu: User, tanggal: CarbonInterface} $konteks */
    private function buatNotifikasi(array $konteks, JadwalDistribusi $dist, TitikLayanan $titik, int $i): void
    {
        ['sppg' => $sppg, 'pemicu' => $pemicu, 'tanggal' => $tanggal] = $konteks;
        $terkirim = $titik->picTerhubung();

        NotifikasiPerjalanan::factory()->create([
            'sppg_id' => $sppg->id,
            'jadwal_distribusi_id' => $dist->id,
            'titik_layanan_id' => $titik->id,
            'dipicu_oleh' => $pemicu->id,
            'penerima_chat_id' => $terkirim ? $titik->pic_telegram_chat_id : null,
            'dialihkan_ke_kepala' => ! $terkirim,
            'waktu_kirim' => $terkirim ? $tanggal->copy()->setTime(9, 0) : null,
            'estimasi_tiba' => $tanggal->copy()->setTime(9, 20 + $i * 10),
            'status_kirim' => $terkirim ? StatusKirim::Terkirim : StatusKirim::TidakTerkirim,
            'pesan' => "Mobil SPPG berangkat menuju {$titik->nama}, estimasi tiba 09:".(20 + $i * 10).' WIB.',
        ]);
    }

    /** @param array{sppg: Sppg, users: array<string, User>, titik: list<TitikLayanan>} $konteks */
    private function buatKeluhan(array $konteks, ?JadwalProduksi $hariIni, ?JadwalProduksi $kemarin): void
    {
        ['sppg' => $sppg, 'users' => $users, 'titik' => $titik] = $konteks;
        FeedbackKeluhan::factory()->kritis()->create([
            'sppg_id' => $sppg->id,
            'titik_layanan_id' => $titik[0]->id,
            'jadwal_produksi_id' => $hariIni?->id,
            'dicatat_oleh' => $users['admin']->id,
            'sumber' => SumberKeluhan::Guru,
            'status' => StatusKeluhan::Baru,
        ]);

        FeedbackKeluhan::factory()->create([
            'sppg_id' => $sppg->id,
            'titik_layanan_id' => $titik[1]->id,
            'jadwal_produksi_id' => $kemarin?->id,
            'dicatat_oleh' => $users['relawan_distribusi']->id,
            'ditangani_oleh' => $users['kepala_sppg']->id,
            'sumber' => SumberKeluhan::OrangTua,
            'kategori' => KategoriKeluhan::PorsiKurang,
            'prioritas' => PrioritasKeluhan::Sedang,
            'status' => StatusKeluhan::Diproses,
            'deskripsi' => 'Porsi nasi dirasa kurang untuk siswa kelas 6',
            'tindak_lanjut' => 'Sedang dihitung ulang porsi per kelas',
        ]);

        FeedbackKeluhan::factory()->selesai()->create([
            'sppg_id' => $sppg->id,
            'titik_layanan_id' => $titik[2]->id,
            'dicatat_oleh' => $users['admin']->id,
            'ditangani_oleh' => $users['kepala_sppg']->id,
            'sumber' => SumberKeluhan::Relawan,
            'kategori' => KategoriKeluhan::Kemasan,
            'prioritas' => PrioritasKeluhan::Rendah,
            'deskripsi' => 'Kemasan lauk bocor saat tiba',
        ]);
    }

    /**
     * @param  array{nominal: int, persen: int}  $cfg
     * @param  list<Pemasok>  $pemasoks
     */
    private function buatKeuangan(Sppg $sppg, array $cfg, User $akuntan, array $pemasoks): void
    {
        $pencairan = PencairanDana::factory()->create([
            'sppg_id' => $sppg->id,
            'dicatat_oleh' => $akuntan->id,
            'periode' => now()->format('Y-m'),
            'sumber_dana' => 'BGN Tahap I (Demo)',
            'nominal' => $cfg['nominal'],
            'tanggal_cair' => now()->startOfMonth()->toDateString(),
            'no_referensi' => 'DEMO-REF-'.$sppg->id.'-'.now()->format('Ym'),
        ]);

        $terpakai = intdiv($cfg['nominal'] * $cfg['persen'], 100);
        $bagi = [
            [KategoriPengeluaran::BahanBaku, 60, 'Belanja bahan pasar (demo)'],
            [KategoriPengeluaran::InsentifRelawan, 20, 'Insentif relawan dapur (demo)'],
            [KategoriPengeluaran::Energi, 12, 'Gas elpiji dan listrik (demo)'],
        ];

        $this->catatPengeluaranKeuangan($sppg, $pencairan, $akuntan, $pemasoks, $bagi, $terpakai);
    }

    /**
     * Pengeluaran per kategori dari satu pencairan; sisa pembulatan masuk transportasi
     * sehingga total tepat sesuai persentase terpakai.
     *
     * @param  list<Pemasok>  $pemasoks
     * @param  list<array{0: KategoriPengeluaran, 1: int, 2: string}>  $bagi
     */
    private function catatPengeluaranKeuangan(Sppg $sppg, PencairanDana $pencairan, User $akuntan, array $pemasoks, array $bagi, int $terpakai): void
    {
        $sisa = $terpakai;
        foreach ($bagi as $n => [$kategori, $persen, $uraian]) {
            $nominal = intdiv($terpakai * $persen, 100);
            $sisa -= $nominal;
            Pengeluaran::factory()->create([
                'sppg_id' => $sppg->id,
                'pencairan_dana_id' => $pencairan->id,
                'pemasok_id' => $kategori === KategoriPengeluaran::BahanBaku ? $pemasoks[0]->id : null,
                'dicatat_oleh' => $akuntan->id,
                'tanggal' => now()->subDays($n + 1)->toDateString(),
                'kategori' => $kategori,
                'uraian' => $uraian,
                'nominal' => $nominal,
            ]);
        }

        Pengeluaran::factory()->create([
            'sppg_id' => $sppg->id,
            'pencairan_dana_id' => $pencairan->id,
            'dicatat_oleh' => $akuntan->id,
            'tanggal' => now()->toDateString(),
            'kategori' => KategoriPengeluaran::Transportasi,
            'uraian' => 'Bahan bakar armada distribusi (demo)',
            'nominal' => $sisa,
        ]);
    }

    /**
     * R-06b-2: contoh pembelian bahan (diajukan/terverifikasi/ditolak) dari pemasok fiktif, serta pengeluaran
     * non-menu berstatus diajukan dan ditolak investor lengkap dengan riwayat persetujuan. Semua fiktif.
     *
     * @param  array<string, User>  $users
     * @param  array<string, BahanBaku>  $bahan
     */
    private function buatPembelianDanPersetujuan(Sppg $sppg, array $users, array $bahan): void
    {
        $pemasok = Pemasok::factory()->create([
            'sppg_id' => $sppg->id,
            'nama' => 'UD Sumber Pangan Fiktif (Demo)',
            'jenis' => JenisPemasok::Umkm,
            'jenis_bahan' => 'Beras dan telur',
            'kontak' => sprintf('0812-0000-7%03d', $sppg->id),
        ]);

        $contoh = [
            [$bahan['Beras'], 50, 12500, StatusPembelianBahan::Diajukan, 0, null],
            [$bahan['Telur'], 20, 28000, StatusPembelianBahan::Terverifikasi, 1, null],
            [$bahan['Beras'], 30, 21000, StatusPembelianBahan::Ditolak, 2, 'Harga melebihi harga pemasok (demo)'],
        ];

        foreach ($contoh as $satu) {
            $this->catatContohPembelian($sppg, $pemasok, $users, $satu);
        }

        $this->buatPengeluaranNonMenu($sppg, $users);
    }

    /**
     * Satu contoh pembelian; yang terverifikasi sekaligus ditautkan ke pengeluarannya.
     *
     * @param  array<string, User>  $users
     * @param  array{0: BahanBaku, 1: int, 2: int, 3: StatusPembelianBahan, 4: int, 5: ?string}  $satu
     */
    private function catatContohPembelian(Sppg $sppg, Pemasok $pemasok, array $users, array $satu): void
    {
        [$b, $jumlah, $harga, $status, $hariLalu, $alasan] = $satu;

        $pembelian = PembelianBahan::factory()->create([
            'sppg_id' => $sppg->id,
            'bahan_baku_id' => $b->id,
            'pemasok_id' => $pemasok->id,
            'tanggal_beli' => now()->subDays($hariLalu)->toDateString(),
            'jumlah' => $jumlah,
            'satuan' => $b->satuan,
            'harga_satuan' => $harga,
            'total' => $jumlah * $harga,
            'catatan' => 'Pembelian contoh (demo)',
            'status' => $status,
            'dicatat_oleh' => $users['staf_gudang']->id,
            'diverifikasi_oleh' => $status === StatusPembelianBahan::Diajukan ? null : $users['akuntan']->id,
            'diverifikasi_pada' => $status === StatusPembelianBahan::Diajukan ? null : now(),
            'alasan_penolakan' => $alasan,
        ]);

        if ($status === StatusPembelianBahan::Terverifikasi) {
            $pengeluaran = Pengeluaran::factory()->create([
                'sppg_id' => $sppg->id,
                'pemasok_id' => $pemasok->id,
                'dicatat_oleh' => $users['akuntan']->id,
                'tanggal' => $pembelian->tanggal_beli->toDateString(),
                'kategori' => KategoriPengeluaran::BahanBaku,
                'uraian' => 'Pembelian '.$b->nama.' '.$jumlah.' '.$b->satuan,
                'nominal' => $jumlah * $harga,
            ]);
            $pengeluaran->forceFill(['pembelian_bahan_id' => $pembelian->id])->save();
            $pembelian->forceFill(['pengeluaran_id' => $pengeluaran->id])->save();
        }
    }

    /** Pengeluaran non-menu: satu menunggu investor, satu ditolak investor (riwayat lengkap). */
    private function buatPengeluaranNonMenu(Sppg $sppg, array $users): void
    {
        // Pengeluaran non-menu: satu menunggu investor, satu ditolak investor (riwayat lengkap).
        $nonMenu = [
            [KategoriPengeluaran::Energi, 'Isi ulang gas elpiji (demo)', 750_000, StatusPersetujuanPengeluaran::Diajukan, StatusPengajuanPengeluaran::Diajukan, null],
            [KategoriPengeluaran::Transportasi, 'Servis mobil distribusi (demo)', 2_400_000, StatusPersetujuanPengeluaran::Ditolak, StatusPengajuanPengeluaran::Ditolak, 'Tunda sampai bulan depan (demo)'],
        ];

        foreach ($nonMenu as [$kategori, $uraian, $nominal, $statusPengeluaran, $statusPengajuan, $catatan]) {
            $pengeluaran = Pengeluaran::factory()->status($statusPengeluaran)->create([
                'sppg_id' => $sppg->id,
                'dicatat_oleh' => $users['akuntan']->id,
                'tanggal' => now()->toDateString(),
                'kategori' => $kategori,
                'uraian' => $uraian,
                'nominal' => $nominal,
            ]);

            PersetujuanPengeluaran::factory()->status($statusPengajuan, $catatan)->create([
                'sppg_id' => $sppg->id,
                'pengeluaran_id' => $pengeluaran->id,
                'kategori' => $kategori->value,
                'nominal' => $nominal,
                'tanggal' => $pengeluaran->tanggal->toDateString(),
                'diajukan_oleh' => $users['akuntan']->id,
            ]);
        }
    }

    private function buatPengajuanMenuDemo(Sppg $sppg, array $bahan, array $users): void
    {
        $menu = Menu::factory()->gizi(['energi' => 630, 'protein' => 23, 'lemak' => 18, 'karbo' => 91, 'serat' => 8])->diajukan()->create([
            'sppg_id' => $sppg->id,
            'nama_menu' => 'Nasi, Ayam Panggang, Sup Wortel (Diajukan)',
            'kelompok_sasaran' => KelompokSasaran::Siswa,
            'siklus' => 'Siklus 2',
        ]);
        foreach (['Beras' => 90, 'Ayam' => 60, 'Wortel' => 45, 'Minyak Goreng' => 6] as $nama => $gram) {
            $menu->bahanBakus()->attach($bahan[$nama]->id, ['gram_per_porsi' => $gram]);
        }

        $hitung = app(BiayaMenuService::class)->hitung($menu->fresh());
        PengajuanMenu::factory()->create([
            'sppg_id' => $sppg->id,
            'menu_id' => $menu->id,
            'menu_versi' => $menu->versi,
            'rincian' => ['menu' => ['nama_menu' => $menu->nama_menu, 'kelompok_sasaran' => 'siswa', 'gizi_per_porsi' => []], 'bahan' => $hitung['bahan'], 'tanggal_acuan' => $hitung['tanggal_acuan']],
            'biaya_per_porsi' => $hitung['biaya_per_porsi'],
            'jumlah_porsi' => $hitung['jumlah_porsi'],
            'sumber_porsi' => $hitung['sumber_porsi'],
            'keterangan_asumsi' => $hitung['keterangan_asumsi'],
            'total_biaya' => $hitung['total_biaya'],
            'catatan_pengaju' => 'Contoh pengajuan untuk demo persetujuan investor.',
            'diajukan_oleh' => $users['ahli_gizi']->id,
        ]);
    }
}
