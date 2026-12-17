<?php

namespace App\Services\Telegram\Bot\Layar;

use App\Enums\Role;
use App\Models\User;
use App\Services\Telegram\Bot\BotAksiTulisService;
use App\Services\Telegram\Bot\BotLayarService;
use Closure;

/**
 * Definisi layar baca modul Bot (R02-B1): id, modul RBAC, judul, rute Mini App, dan SEKSI daftar (sumber tool baca
 * katalog + argumen + WHITELIST kolom tampil + pemformat baris). Kolom di luar whitelist tidak pernah mencapai
 * penyaji (BotLayarService memotong payload tool), jadi mis. `uraian` pengeluaran tidak mungkin tampil di chat.
 * Hak sebenarnya tetap dari config/rbac.php lewat BotNavigasi + isAvailableFor tool; modul/hak di sini harus sama
 * dengan matriks BotLayarRegistry::MENU (divalidasi saat registri dibangun).
 *
 * Layar non-daftar (Rekap, Keuangan, Anggaran, Penerima Manfaat agregat, Tim, Profil, Persetujuan Menu) berupa kelas sendiri.
 */
final class DefinisiLayar
{
    /** @return list<LayarBaca> */
    public static function semua(): array
    {
        $layanan = app(BotLayarService::class);
        $daftar = fn (string $id, string $modul, string $judul, array $seksi, ?string $rute = null): LayarDaftar => new LayarDaftar($layanan, $id, $modul, $judul, $seksi, $rute);

        $hariIni = fn (): array => ['dari' => FormatLayar::hariIni(), 'sampai' => FormatLayar::hariIni()];

        return [
            ...self::jadwalDanDistribusi($daftar, $hariIni),
            ...self::armadaDanKeluhan($daftar, $layanan),
            ...self::stokDanProduksi($daftar),
            ...self::mutuDanLog($daftar, $hariIni),
            ...self::layananDanMenu($daftar),
            ...self::keuanganDanPembelian($daftar),

            // Layar berkelas sendiri.
            app(LayarRekap::class),
            app(LayarKeuangan::class),
            app(LayarAnggaran::class),
            app(LayarAgregatPenerima::class),
            app(LayarTim::class),
            app(LayarProfil::class),
            app(LayarPengajuanMenu::class),
            app(LayarMulaiPerjalanan::class),
            app(LayarDashboard::class),
            // Petunjuk alur draf (R-02 PR-3 C2): bot tidak menulis; konfirmasi draf di Mini App.
            ...array_map(fn (string $kode): LayarAlurDraf => new LayarAlurDraf($kode), LayarAlurDraf::semuaId()),
        ];
    }

    /** @return list<LayarBaca> */
    private static function jadwalDanDistribusi(callable $daftar, callable $hariIni): array
    {
        return [
            // Jadwal produksi dan distribusi hari ini (seksi yang tool-nya tidak tersedia bagi unit relawan dilewati).
            $daftar('jd', 'jadwal', 'Jadwal Hari Ini', [
                new SeksiDaftar('jadwal_produksi', 'Produksi', ['jam_mulai_masak', 'menu', 'target_porsi', 'status'],
                    self::formatBaris('%s %s, %s porsi [%s]', [['jam', 'jam_mulai_masak'], ['nama', 'menu'], ['angka', 'target_porsi'], ['label', 'status']]),
                    $hariIni, 'Tidak ada jadwal produksi hari ini.'),
                new SeksiDaftar('jadwal_distribusi', 'Distribusi', ['jam_berangkat', 'jam_rencana_tiba', 'titik_layanan', 'armada', 'pengemudi', 'jumlah_porsi', 'status'],
                    self::formatBaris('%s-%s %s, %s porsi, %s (pengemudi %s) [%s]', [['jam', 'jam_berangkat'], ['jam', 'jam_rencana_tiba'], ['nama', 'titik_layanan'], ['angka', 'jumlah_porsi'], ['nama', 'armada'], ['nama', 'pengemudi'], ['label', 'status']]),
                    $hariIni, 'Tidak ada jadwal distribusi hari ini.'),
            ], '/jadwal'),

            // Distribusi hari ini: jadwal + bukti serah terima (tanpa foto/koordinat/catatan).
            $daftar('ds', 'bukti-distribusi', 'Distribusi Hari Ini', [
                new SeksiDaftar('jadwal_distribusi', 'Jadwal', ['jam_berangkat', 'titik_layanan', 'jumlah_porsi', 'status'],
                    self::formatBaris('%s %s, %s porsi [%s]', [['jam', 'jam_berangkat'], ['nama', 'titik_layanan'], ['angka', 'jumlah_porsi'], ['label', 'status']]),
                    $hariIni, 'Tidak ada jadwal distribusi hari ini.'),
                new SeksiDaftar('bukti_distribusi', 'Bukti serah terima', ['titik_layanan', 'waktu_tiba', 'porsi_diterima', 'terlambat', 'menit_keterlambatan'],
                    self::formatBaris('%s: tiba %s, %s porsi diterima%s', [['nama', 'titik_layanan'], ['tanggal', 'waktu_tiba'], ['angka', 'porsi_diterima'], ['syarat', 'terlambat', ', terlambat %s menit', [['angka', 'menit_keterlambatan']]]]),
                    $hariIni, 'Belum ada bukti distribusi hari ini.'),
            ], '/bukti-distribusi'),
        ];
    }

    /** @return list<LayarBaca> */
    private static function armadaDanKeluhan(callable $daftar, BotLayarService $layanan): array
    {
        return [
            // Armada dan pengemudi (plat + status; pengemudi hanya inisial + ID, tanpa SIM/HP).
            $daftar('ar', 'armada', 'Armada', [
                new SeksiDaftar('armada', 'Armada', ['plat_nomor', 'jenis', 'kapasitas_box', 'status'],
                    self::formatBaris('%s (%s), %s box [%s]', [['nama', 'plat_nomor'], ['nama', 'jenis'], ['angka', 'kapasitas_box'], ['label', 'status']]),
                    [], 'Belum ada armada.'),
                new SeksiDaftar('pengemudi', 'Pengemudi (inisial)', ['id', 'nama', 'is_active'],
                    self::formatBaris('%s #%s [%s]', [['nama', 'nama'], ['angka', 'id'], ['pilih', 'is_active', 'aktif', 'nonaktif', false]]),
                    [], 'Belum ada pengemudi.'),
            ], '/armada'),

            // Keluhan terbuka (deskripsi sudah tersamar + terpotong oleh RecordPresenter; di chat dipotong lagi).
            // PR-3: tombol "Proses keluhan #id" (baru -> diproses, berkonfirmasi) hanya untuk peran berhak (BotAksiTulisService).
            new LayarDaftar($layanan, 'kl', 'keluhan', 'Keluhan Terbuka', [
                new SeksiDaftar('keluhan', 'Keluhan', ['id', 'kategori', 'prioritas', 'status', 'titik_layanan', 'deskripsi', 'created_at'],
                    self::formatBaris("#%s [%s] %s - %s (%s, %s)\n  %s", [['angka', 'id'], ['hurufBesar', 'prioritas', '-'], ['label', 'kategori'], ['nama', 'titik_layanan'], ['label', 'status'], ['tanggal', 'created_at'], ['teks', 'deskripsi', null, 100]]),
                    ['terbuka' => true], 'Tidak ada keluhan terbuka.'),
            ], '/keluhan', fn (User $u, int $sppg, KonteksLayar $k, array $baris): array => app(BotAksiTulisService::class)->tombolKeluhan($u, $sppg, $k, $baris)),
        ];
    }

    /** @return list<LayarBaca> */
    private static function stokDanProduksi(callable $daftar): array
    {
        return [
            // Stok bahan baku.
            $daftar('st', 'bahan-baku', 'Stok Bahan Baku', [
                new SeksiDaftar('bahan_baku', 'Stok', ['kode', 'nama', 'satuan', 'stok', 'stok_minimum', 'kedaluwarsa_terdekat'],
                    self::formatStok(), [], 'Belum ada data bahan baku.'),
            ], '/bahan-baku'),
            $daftar('sm', 'bahan-baku', 'Stok Menipis', [
                new SeksiDaftar('bahan_baku', 'Stok menipis', ['kode', 'nama', 'satuan', 'stok', 'stok_minimum', 'kedaluwarsa_terdekat'],
                    self::formatStok(), ['menipis' => true], 'Tidak ada stok yang menipis.'),
            ], '/bahan-baku/stok-menipis'),
            // `akan_kedaluwarsa` = kedaluwarsa dalam 3 hari ke depan DAN yang sudah lewat (tanggal <= hari ini + 3).
            $daftar('kd', 'bahan-baku', 'Kedaluwarsa', [
                new SeksiDaftar('bahan_baku', 'Kedaluwarsa', ['kode', 'nama', 'satuan', 'stok', 'stok_minimum', 'kedaluwarsa_terdekat'],
                    self::formatBaris('%s - kedaluwarsa %s%s', [['nama', 'nama'], ['hari', 'kedaluwarsa_terdekat'], ['lewat', 'kedaluwarsa_terdekat']]),
                    ['akan_kedaluwarsa' => true], 'Tidak ada bahan yang akan atau sudah kedaluwarsa.'),
            ], '/bahan-baku/kedaluwarsa-dekat'),

        ];
    }

    /** @return list<LayarBaca> */
    private static function mutuDanLog(callable $daftar, callable $hariIni): array
    {
        return [
            // Pemeriksaan mutu terbaru.
            $daftar('mt', 'mutu', 'Pemeriksaan Mutu', [
                new SeksiDaftar('pemeriksaan_mutu', 'Mutu', ['tanggal_produksi', 'waktu_pemeriksaan', 'suhu_makanan_c', 'hasil'],
                    self::formatBaris('%s, suhu %s C: %s', [['tanggal', 'waktu_pemeriksaan'], ['angka', 'suhu_makanan_c'], ['hurufBesar', 'hasil', '-']]),
                    [], 'Belum ada pemeriksaan mutu.'),
            ], '/mutu'),

            // Log produksi hari ini; relawan hanya log miliknya (filter milik_saya, aturan bot-saja).
            $daftar('lg', 'log-produksi', 'Log Produksi Hari Ini', [
                new SeksiDaftar('log_produksi', 'Log', ['kode_batch', 'realisasi_porsi', 'sisa_makanan_kg', 'jam_selesai'],
                    self::formatBaris('Batch %s: %s porsi, sisa %s kg, selesai %s', [['nama', 'kode_batch'], ['angka', 'realisasi_porsi'], ['angka', 'sisa_makanan_kg'], ['jam', 'jam_selesai']]),
                    fn (User $u) => $hariIni() + ($u->role === Role::Relawan ? ['milik_saya' => true] : []),
                    'Belum ada log produksi hari ini.'),
            ], '/log-produksi'),
        ];
    }

    /** @return list<LayarBaca> */
    private static function layananDanMenu(callable $daftar): array
    {
        return [
            // Titik layanan (PIC inisial, tanpa telepon/alamat).
            $daftar('tl', 'titik-layanan', 'Titik Layanan', [
                new SeksiDaftar('titik_layanan', 'Titik layanan', ['nama', 'jenis', 'jarak_km', 'jumlah_sasaran', 'pic_nama', 'is_active'],
                    self::formatBaris('%s (%s), %s km, %s sasaran, PIC %s%s', [['nama', 'nama'], ['label', 'jenis'], ['angka', 'jarak_km'], ['angka', 'jumlah_sasaran'], ['nama', 'pic_nama'], ['pilih', 'is_active', '', ' [nonaktif]', true]]),
                    [], 'Belum ada titik layanan.'),
            ], '/titik-layanan'),

            // Notifikasi perjalanan yang sedang berjalan.
            $daftar('np', 'notifikasi-perjalanan', 'Perjalanan Aktif', [
                new SeksiDaftar('notifikasi_perjalanan', 'Perjalanan', ['titik_layanan', 'status_perjalanan', 'status_kirim', 'estimasi_tiba', 'waktu_berangkat'],
                    self::formatBaris('%s: %s, estimasi tiba %s (notifikasi %s)', [['nama', 'titik_layanan'], ['label', 'status_perjalanan'], ['tanggal', 'estimasi_tiba'], ['label', 'status_kirim']]),
                    ['aktif' => true], 'Tidak ada perjalanan yang sedang berjalan.'),
            ], '/notifikasi-perjalanan'),

            // Menu dan gizi (terbaru) serta menu hari ini.
            $daftar('mg', 'menu-gizi', 'Menu dan Gizi', [
                new SeksiDaftar('menu', 'Menu', ['nama_menu', 'kelompok_sasaran', 'tanggal_sajian', 'energi_kkal', 'protein_g'],
                    self::formatMenu(), [], 'Belum ada menu.'),
            ], '/menu-gizi'),
            $daftar('mh', 'menu-gizi', 'Menu Hari Ini', [
                new SeksiDaftar('menu', 'Menu', ['nama_menu', 'kelompok_sasaran', 'tanggal_sajian', 'energi_kkal', 'protein_g'],
                    self::formatMenu(), fn () => ['dari' => FormatLayar::hariIni(), 'sampai' => FormatLayar::hariIni()], 'Tidak ada menu untuk hari ini.'),
            ], '/menu-gizi'),
        ];
    }

    /** @return list<LayarBaca> */
    private static function keuanganDanPembelian(callable $daftar): array
    {
        return [
            // Keuangan: pencairan dan pengeluaran. `uraian` pengeluaran TIDAK ada di whitelist (keputusan v1, A7).
            $daftar('pc', 'keuangan', 'Pencairan Dana', [
                new SeksiDaftar('pencairan_dana', 'Pencairan', ['tanggal_cair', 'periode', 'sumber_dana', 'nominal'],
                    self::formatBaris('%s: %s (%s, periode %s)', [['hari', 'tanggal_cair'], ['rupiah', 'nominal', 0], ['nama', 'sumber_dana'], ['nama', 'periode']]),
                    [], 'Belum ada pencairan dana.'),
            ], '/keuangan'),
            $daftar('pk', 'keuangan', 'Pengeluaran', [
                new SeksiDaftar('pengeluaran', 'Pengeluaran', ['tanggal', 'kategori', 'nominal', 'melebihi_anggaran', 'status_persetujuan'],
                    self::formatBaris('%s: %s, %s [%s]%s', [['hari', 'tanggal'], ['label', 'kategori'], ['rupiah', 'nominal', 0], ['label', 'status_persetujuan'], ['syarat', 'melebihi_anggaran', ' melebihi anggaran', []]]),
                    [], 'Belum ada pengeluaran.'),
            ], '/keuangan/pengeluaran'),

            // Pemasok (tanpa kontak/alamat) dan pembelian bahan (pintasan v1; verifikasi tetap di Mini App).
            $daftar('pe', 'pemasok', 'Pemasok', [
                new SeksiDaftar('pemasok', 'Pemasok', ['nama', 'jenis', 'jenis_bahan', 'is_active'],
                    self::formatBaris('%s (%s), bahan: %s%s', [['nama', 'nama'], ['label', 'jenis'], ['nama', 'jenis_bahan'], ['pilih', 'is_active', '', ' [nonaktif]', true]]),
                    [], 'Belum ada pemasok.'),
            ], '/pemasok'),
            $daftar('pb', 'pembelian-bahan', 'Pembelian Bahan', [
                new SeksiDaftar('pembelian_bahan', 'Pembelian', ['tanggal_beli', 'bahan', 'jumlah', 'satuan', 'total', 'status'],
                    self::formatBaris('%s: %s %s %s, %s [%s]', [['hari', 'tanggal_beli'], ['nama', 'bahan'], ['angka', 'jumlah'], ['nama', 'satuan'], ['rupiah', 'total', 0], ['label', 'status']]),
                    [], 'Belum ada pembelian bahan.'),
            ], '/pembelian-bahan'),
        ];
    }

    /** @return Closure(array<string, mixed>): string */
    private static function formatStok(): Closure
    {
        return self::formatBaris('%s: %s %s (min %s)%s%s', [
            ['nama', 'nama'], ['angka', 'stok'], ['nama', 'satuan'], ['angka', 'stok_minimum'],
            ['menipis', 'stok', 'stok_minimum'], ['kedaluwarsa', 'kedaluwarsa_terdekat'],
        ]);
    }

    /** @return Closure(array<string, mixed>): string */
    private static function formatMenu(): Closure
    {
        return self::formatBaris('%s %s (%s): %s kkal, protein %s g', [
            ['hari', 'tanggal_sajian'], ['nama', 'nama_menu'], ['label', 'kelompok_sasaran'],
            ['angka', 'energi_kkal'], ['angka', 'protein_g'],
        ]);
    }

    /**
     * Pemformat satu baris daftar dari pola sprintf + spesifikasi isian, agar definisi layar cukup
     * menyatakan kolom dan cara tampilnya tanpa closure sprintf berulang. Tiap isian:
     * [metode, kunci] / [metode, kunci, bawaan] memakai metode FormatLayar (jam, nama, angka, label,
     * tanggal, hari, rupiah); bentuk khusus: ['pilih', kunci, teksBenar, teksSalah, bawaan],
     * ['syarat', kunci, pola, isianBersarang], ['lewat', kunci], ['menipis', kunciStok, kunciMinimum],
     * ['kedaluwarsa', kunci], ['hurufBesar', kunci, bawaan], ['teks', kunci, bawaan, maks].
     *
     * @param  list<list<mixed>>  $isian
     * @return Closure(array<string, mixed>): string
     */
    private static function formatBaris(string $pola, array $isian): Closure
    {
        return fn (array $baris): string => sprintf($pola, ...array_map(fn (array $spesifikasi): string => self::isian($baris, $spesifikasi), $isian));
    }

    /**
     * @param  array<string, mixed>  $baris
     * @param  list<mixed>  $spesifikasi
     */
    private static function isian(array $baris, array $spesifikasi): string
    {
        return self::isianSyarat($baris, $spesifikasi)
            ?? self::isianTeks($baris, $spesifikasi)
            ?? FormatLayar::{$spesifikasi[0]}($baris[$spesifikasi[1]] ?? ($spesifikasi[2] ?? null));
    }

    /**
     * Isian bersyarat (pilih/syarat/lewat/menipis); null bila bukan bentuk ini.
     *
     * @param  array<string, mixed>  $baris
     * @param  list<mixed>  $spesifikasi
     */
    private static function isianSyarat(array $baris, array $spesifikasi): ?string
    {
        return match ($spesifikasi[0]) {
            'pilih' => ($baris[$spesifikasi[1]] ?? $spesifikasi[4]) ? $spesifikasi[2] : $spesifikasi[3],
            'syarat' => ($baris[$spesifikasi[1]] ?? false) ? sprintf($spesifikasi[2], ...array_map(fn (array $sub): string => self::isian($baris, $sub), $spesifikasi[3])) : '',
            'lewat' => self::lewat($baris[$spesifikasi[1]] ?? null) ? ' [SUDAH LEWAT]' : '',
            'menipis' => isset($baris[$spesifikasi[1]], $baris[$spesifikasi[2]]) && (float) $baris[$spesifikasi[1]] <= (float) $baris[$spesifikasi[2]] ? ' [MENIPIS]' : '',
            default => null,
        };
    }

    /**
     * Isian teks khusus (kedaluwarsa/hurufBesar/teks); null bila bukan bentuk ini.
     *
     * @param  array<string, mixed>  $baris
     * @param  list<mixed>  $spesifikasi
     */
    private static function isianTeks(array $baris, array $spesifikasi): ?string
    {
        return match ($spesifikasi[0]) {
            'kedaluwarsa' => ($baris[$spesifikasi[1]] ?? null) === null ? '' : ', kedaluwarsa '.FormatLayar::hari($baris[$spesifikasi[1]]),
            'hurufBesar' => strtoupper((string) ($baris[$spesifikasi[1]] ?? $spesifikasi[2])),
            'teks' => FormatLayar::teks($baris[$spesifikasi[1]] ?? null, $spesifikasi[3]),
            default => null,
        };
    }

    private static function lewat(mixed $tanggal): bool
    {
        return is_string($tanggal) && substr($tanggal, 0, 10) < FormatLayar::hariIni();
    }
}
