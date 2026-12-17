# SCRUM-23 · Uji login melalui Laravel Dusk

Setelah [menyiapkan lingkungan Dusk](panduan-dusk-tim.md), jalankan [Pbi01LoginTest.php](../../tests/Browser/Pbi01LoginTest.php) dari akar proyek.

```powershell
php vendor/bin/phpunit -c phpunit.dusk.xml tests/Browser/Pbi01LoginTest.php
```

## Dua skenario yang diperiksa

1. Kirim formulir login kosong. Kolom wajib menampilkan pesan validasi, kolom kode belum muncul dan cookie sesi belum dibuat.
2. Gunakan akun fiktif untuk meminta kode. Kode salah harus ditolak tanpa membuka sesi. Kode benar membuka sesi yang bertahan ketika halaman dimuat ulang. Setelah pengguna keluar dan mengonfirmasi, cookie hilang dan akses kembali ke halaman sesi mengarah ke login.

## Menelusuri kegagalan

Jika pengujian berhenti sebelum formulir tampil, periksa hasil build dan kecocokan versi browser di [panduan tim](panduan-dusk-tim.md). Jika gagal pada tahap verifikasi, periksa metode `mintaKode` di [KasusDusk](../../tests/Browser/Support/KasusDusk.php) dan metode `pasangBotUji` di [LingkunganDusk](../../tests/Browser/Support/LingkunganDusk.php). Bot simulasi menerima kode secara lokal. Jangan sertakan kode, cookie atau kredensial di bukti pengujian.
