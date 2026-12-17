# Panduan Laravel Dusk SiGAP SPPG

Suite ini menguji antarmuka web melalui Chrome tanpa jendela. Tabel ini mencakup PBI 01 sampai 14. PBI 01 memiliki dua skenario dalam satu berkas. Gunakan perintah daftar tes di bawah untuk melihat semua skenario yang tersedia pada branch yang sedang diuji.

## Persiapan pada Windows

Gunakan terminal PowerShell di akar checkout pengujian dengan PHP 8.4, ekstensi SQLite, Composer, Node.js 22, npm dan Google Chrome. Pastikan Composer memasang dependensi pengembangan, termasuk Laravel Dusk. Jika proyek belum dikonfigurasi, ikuti [README](../../README.md) untuk penyiapan lokal.

```powershell
composer install
npm.cmd ci
npm.cmd run build
php artisan dusk:chrome-driver --detect
php vendor/bin/phpunit -c phpunit.dusk.xml --list-tests
```

Perintah terakhir hanya menampilkan skenario yang ditemukan. Setelah memperbarui Chrome, jalankan lagi perintah deteksi ChromeDriver. Ulangi build jika kode antarmuka berubah.

## Eksekusi dan bukti hasil

Jalankan satu suite dalam satu waktu. Perintah berikut menjalankan semua tes dan menyimpan laporan JUnit di direktori sementara pengguna.

```powershell
$laporan = Join-Path $env:TEMP ("sigap-dusk-" + (Get-Date -Format yyyyMMdd-HHmmss) + ".xml")
php vendor/bin/phpunit -c phpunit.dusk.xml --log-junit $laporan
$LASTEXITCODE
```

Untuk menjalankan satu PBI, ganti nomor filter berikut sesuai tabel. Contoh ini mencakup kedua berkas PBI 09.

```powershell
php vendor/bin/phpunit -c phpunit.dusk.xml --filter Pbi09
```

Catat commit dengan `git rev-parse --short HEAD`, versi Chrome dan ChromeDriver, jumlah tes, pemeriksaan, kegagalan, galat dan tes yang dilewati. Pastikan hasil berasal dari commit yang ditinjau. Pengujian browser memerlukan eksekusi suite [phpunit.dusk.xml](../../phpunit.dusk.xml) tersendiri.

## Cakupan per PBI

| PBI | Fitur | Hal yang diperiksa | Kode tes |
| --- | --- | --- | --- |
| 01 | Login Akun | Form kosong, kode salah dan benar, sesi setelah muat ulang, lalu keluar | [Login](../../tests/Browser/Pbi01LoginTest.php) |
| 02 | Notifikasi Perjalanan Mobil ke Tujuan | Riwayat, rincian dan penyimpanan status tiba | [NotifikasiPerjalanan](../../tests/Browser/Pbi02NotifikasiPerjalananTest.php) · [StatusPerjalanan](../../tests/Browser/Pbi02StatusPerjalananTest.php) |
| 03 | Data SPPG | Perubahan kapasitas SPPG sendiri | [Sppg](../../tests/Browser/Pbi03SppgTest.php) |
| 04 | Data Titik Layanan | Validasi formulir, pencarian dan penonaktifan | [StatusTitikLayanan](../../tests/Browser/Pbi04StatusTitikLayananTest.php) · [TitikLayanan](../../tests/Browser/Pbi04TitikLayananTest.php) |
| 05 | Data Penerima Manfaat | Pemisahan data antar-SPPG, titik layanan dan alergi | [PenerimaManfaat](../../tests/Browser/Pbi05PenerimaManfaatTest.php) |
| 06 | Data Bahan Baku | Filter stok di bawah ambang | [BahanBaku](../../tests/Browser/Pbi06BahanBakuTest.php) |
| 07 | Data Pemasok | Pencarian dan detail kontak | [Pemasok](../../tests/Browser/Pbi07PemasokTest.php) |
| 08 | Data Menu dan Gizi | Sasaran, siklus dan status persetujuan | [MenuGizi](../../tests/Browser/Pbi08MenuGiziTest.php) |
| 09 | Data Jadwal Produksi dan Distribusi | Target, alokasi dan filter jadwal selesai | [FilterJadwalProduksi](../../tests/Browser/Pbi09FilterJadwalProduksiTest.php) · [JadwalProduksiDistribusi](../../tests/Browser/Pbi09JadwalProduksiDistribusiTest.php) |
| 10 | Data Log Produksi Harian | Capaian, validasi realisasi dan penyaringan jadwal mendatang | [LogProduksiHarian](../../tests/Browser/Pbi10LogProduksiHarianTest.php) · [ValidasiLogProduksi](../../tests/Browser/Pbi10ValidasiLogProduksiTest.php) |
| 11 | Data Pemeriksaan Mutu dan Keamanan Pangan | Filter hasil mutu dan peringatan distribusi | [PemeriksaanMutuPangan](../../tests/Browser/Pbi11PemeriksaanMutuPanganTest.php) |
| 12 | Data Armada dan Pengemudi | Filter servis dan rincian pengemudi | [ArmadaPengemudi](../../tests/Browser/Pbi12ArmadaPengemudiTest.php) |
| 13 | Data Bukti Distribusi | Penerima, berita acara dan selisih porsi | [BuktiDistribusi](../../tests/Browser/Pbi13BuktiDistribusiTest.php) |
| 14 | Data Keuangan | Pencairan, pengeluaran dan koreksi nominal nol | [Keuangan](../../tests/Browser/Pbi14KeuanganTest.php) · [ValidasiPencairan](../../tests/Browser/Pbi14ValidasiPencairanTest.php) |

PBI 15 dan 16 didokumentasikan terpisah dalam [PR #220](https://github.com/PPL-KelompokD-SI4807/apk-sigap-sppg-dummy/pull/220) dan [PR #221](https://github.com/PPL-KelompokD-SI4807/apk-sigap-sppg-dummy/pull/221).

## Lingkungan dan diagnosis

- [KasusDusk](../../tests/Browser/Support/KasusDusk.php) membuat data fiktif, database SQLite sementara dan server lokal per skenario. Tidak perlu menjalankan migrasi manual pada database kerja.
- [LingkunganDusk](../../tests/Browser/Support/LingkunganDusk.php) menyimulasikan pengiriman kode Telegram. Pengiriman pesan di perangkat pengguna memerlukan pengujian terpisah.
- Jika aplikasi gagal dibuka, pastikan `public/web/index.html` tersedia setelah build. Jika sesi Chrome gagal dibuat, periksa kecocokan Chrome dan ChromeDriver serta izin menjalankan proses lokal.
- Bila tes gagal, periksa bukti yang tersedia di `storage/framework/testing/dusk/`. Tinjau dan samarkan data sensitif sebelum membagikan tangkapan layar atau log.
- Lihat [uji login SCRUM-23](uji-dusk-scrum-23.md) untuk menelusuri alur autentikasi.

## Peninjauan

Untuk perubahan berikutnya, buat branch dari `develop` dan pisahkan PR per PBI. Cantumkan langkah reproduksi dan hasil eksekusi. Minta anggota lain meninjau skenario dan bukti pengujian sebelum merge.
