# Test case black box: pengelolaan data titik layanan (PBI 3)

Endpoint dasar: `/api/v1/titik-layanan`. Ekspektasi disusun dari aturan validasi dan hak akses di kode.
Kolom **Hasil aktual** dan **Status** diisi saat pengujian dijalankan.

Tanggal uji:
Penguji:
Lingkungan:

| ID | Skenario | Peran | Langkah / input | Hasil yang diharapkan | Hasil aktual | Status |
|---|---|---|---|---|---|---|
| TL-01 | Tambah data lengkap yang valid | Kepala SPPG | POST, semua kolom wajib diisi benar | 201, data tersimpan di SPPG sendiri |  |  |
| TL-02 | Tambah tanpa nama | Kepala SPPG | POST tanpa `nama` | 422 pada `nama` |  |  |
| TL-03 | Tambah tanpa jenis | Kepala SPPG | POST tanpa `jenis` | 422 pada `jenis` |  |  |
| TL-04 | Jenis tidak dikenal | Kepala SPPG | `jenis` = `kantor` | 422 pada `jenis` |  |  |
| TL-05 | Tambah tanpa alamat | Kepala SPPG | POST tanpa `alamat` | 422 pada `alamat` |  |  |
| TL-06 | Tambah tanpa nama PIC | Kepala SPPG | POST tanpa `pic_nama` | 422 pada `pic_nama` |  |  |
| TL-07 | Nama terlalu panjang | Kepala SPPG | `nama` 256 karakter | 422 pada `nama` |  |  |
| TL-08 | Jarak batas bawah | Kepala SPPG | `jarak_km` = 0 | 201, data tersimpan |  |  |
| TL-09 | Jarak negatif | Kepala SPPG | `jarak_km` = -1 | 422 pada `jarak_km` |  |  |
| TL-10 | Jarak melewati batas | Kepala SPPG | `jarak_km` = 10000 | 422 pada `jarak_km` |  |  |
| TL-11 | Jumlah sasaran batas atas | Kepala SPPG | `jumlah_sasaran` = 100000 | 201, data tersimpan |  |  |
| TL-12 | Jumlah sasaran melewati batas | Kepala SPPG | `jumlah_sasaran` = 100001 | 422 pada `jumlah_sasaran` |  |  |
| TL-13 | Jumlah sasaran pecahan | Kepala SPPG | `jumlah_sasaran` = 10.5 | 422 pada `jumlah_sasaran` |  |  |
| TL-14 | Cari menurut alamat | Kepala SPPG | GET `?q=` sebagian alamat | 200, hanya data yang cocok |  |  |
| TL-15 | Ubah dengan data valid | Kepala SPPG | PATCH `nama` baru | 200, nama berubah |  |  |
| TL-16 | Ubah dengan nama kosong | Kepala SPPG | PATCH `nama` kosong | 422, data lama tetap |  |  |
| TL-17 | Hapus titik layanan | Kepala SPPG | DELETE titik milik sendiri | 204, hilang dari daftar |  |  |
| TL-18 | Investor membuka daftar | Investor | GET daftar | 403 |  |  |
| TL-19 | Relawan distribusi menghapus | Relawan distribusi | DELETE titik | 403, data tetap |  |  |
| TL-20 | Akses tanpa login | Tanpa token | GET daftar | 401 |  |  |
