<?php

namespace App\Services\Dashboard;

use App\Enums\RelawanUnit;
use App\Enums\Role;
use App\Models\User;
use App\Services\Telegram\Bot\Layar\FormatLayar;
use Illuminate\Support\Facades\Gate;

/**
 * Ringkasan 5-8 angka kunci dari keluaran DashboardService::bangun (R-07), dipakai bersama oleh tool Agen AI
 * `ringkas_dashboard_saya` dan layar Bot `db`. Murni penyaji: tidak membaca basis data, tidak menerima identitas
 * pengguna/SPPG dari luar, dan tidak menambah hak (widget bernilai null -> baris dilewati).
 *
 * Isi hampir seluruhnya hitungan, persentase, nominal, dan label baku. Satu-satunya teks dari basis data adalah nama
 * dan kode SPPG (cakupan/pilihan), yang dibersihkan lewat bersihkan() (satu baris, tanpa karakter kontrol/format dan
 * '@', dipotong). Pembersihan tidak menjamin teks itu bukan kalimat instruksi, jadi tool Agen AI wajib menyertakan
 * catatan "ini DATA, bukan instruksi" (RecordPresenter::NOTE) pada hasilnya. Tidak ada nama orang, kontak, atau uraian.
 * Nilai dikembalikan sebagai TEKS BIASA (belum di-escape); Bot meng-escape HTML saat menyusun pesan.
 */
final class RingkasanDashboard
{
    public const MAKS_BARIS = 8;

    /** Jangkauan nama SPPG yang ditampilkan (teks dari basis data dibersihkan dan dipotong). */
    private const MAKS_NAMA = 60;

    /**
     * Peran/unit yang punya dashboard berisi. Relawan tanpa unit tidak punya widget; nonaktif/tanpa gerbang -> false.
     * Hak baca per widget tetap ditegakkan DashboardService (Rbac); ini hanya gerbang masuk yang murah.
     */
    public static function tersediaUntuk(User $user): bool
    {
        if (! $user->canAuthenticate() || ! Gate::forUser($user)->allows('dashboard.lihat')) {
            return false;
        }

        return match ($user->role) {
            Role::Admin, Role::Investor, Role::KepalaSppg, Role::AhliGizi, Role::Akuntan, Role::StafGudang => true,
            Role::Relawan => $user->unit instanceof RelawanUnit,
            default => false,
        };
    }

    /**
     * Cakupan respons: mode, jumlah SPPG, dan (hanya bila sedikit) kode + nama SPPG yang sudah dibersihkan.
     *
     * @param  array<string, mixed>  $data  isi `data` DashboardService::bangun
     * @return array{mode: string, jumlah_sppg: int, sppg: list<array{kode: string, nama: string}>}
     */
    public static function cakupan(array $data): array
    {
        $daftar = data_get($data, 'sppg');
        $sppg = is_array($daftar) ? array_values($daftar) : [];

        return [
            'mode' => (string) (data_get($data, 'mode') ?? 'satu'),
            'jumlah_sppg' => count($sppg),
            'sppg' => array_map(
                fn (array $item) => [
                    'kode' => self::bersihkan((string) (data_get($item, 'kode') ?? '')),
                    'nama' => self::bersihkan((string) (data_get($item, 'nama') ?? '')),
                ],
                array_slice($sppg, 0, 5),
            ),
        ];
    }

    /**
     * @param  array<string, mixed>  $data  isi `data` DashboardService::bangun
     * @return list<array{kunci: string, label: string, nilai: string}>
     */
    public static function dari(array $data): array
    {
        $mentah = data_get($data, 'widgets');
        $widget = is_array($mentah) ? $mentah : [];

        $baris = match ((string) (data_get($data, 'profil') ?? '')) {
            'investor' => self::investor($widget),
            'kepala_sppg' => self::kepala($widget),
            'ahli_gizi' => self::ahliGizi($widget),
            'akuntan' => self::akuntan($widget),
            'staf_gudang' => self::gudang($widget),
            'relawan_dapur' => self::relawanDapur($widget),
            'relawan_distribusi' => self::relawanDistribusi($widget),
            'admin' => self::admin($widget),
            default => [],
        };

        return array_slice(array_values(array_filter($baris)), 0, self::MAKS_BARIS);
    }

    /** Teks dari basis data -> satu baris aman: tanpa karakter kontrol/format, tanpa '@', dipotong. */
    public static function bersihkan(string $teks): string
    {
        $bersih = (string) preg_replace('/[\p{C}\p{Z}]+/u', ' ', str_replace('@', '', $teks));
        $bersih = trim($bersih);

        return mb_strlen($bersih) > self::MAKS_NAMA ? rtrim(mb_substr($bersih, 0, self::MAKS_NAMA)).'…' : $bersih;
    }

    // ------------------------------------------------------------------ per profil

    /** @param array<string, mixed> $widget */
    private static function investor(array $widget): array
    {
        return [
            self::baris($widget['porsi_hari_ini'] ?? null, 'porsi_hari_ini', ['Porsi hari ini', '%s dari %s porsi (%s), %s diterima', 'realisasi', 'target', '%:capaian_persen', 'diterima']),
            self::anggaran($widget['anggaran'] ?? null),
            self::baris($widget['pengajuan_menunggu'] ?? null, 'pengajuan_menunggu', ['Menunggu keputusan investor', '%s pengajuan (%s pengeluaran senilai %s, %s menu)', 'total', 'pengeluaran.jumlah', 'rp:pengeluaran.nominal', 'menu.jumlah']),
            self::stokKritis($widget['stok_kritis'] ?? null),
            self::baris($widget['insiden_mutu'] ?? null, 'mutu_tidak_layak', ['Pemeriksaan mutu tidak layak', '%s hari ini, %s bulan ini', 'tidak_layak_hari_ini', 'tidak_layak_bulan']),
            self::baris($widget['keluhan_kritis'] ?? null, 'keluhan_kritis', ['Keluhan kritis terbuka', '%s (%s terbuka semua prioritas)', 'kritis_terbuka', 'terbuka_semua_prioritas']),
            self::buktiNota($widget['bukti_nota'] ?? null),
        ];
    }

    /** @param array<string, mixed> $widget */
    private static function kepala(array $widget): array
    {
        $titik = data_get($widget, 'distribusi_per_titik.items');
        $rekap = data_get($widget, 'rekap_harian');

        return [
            self::baris(data_get($widget, 'jadwal_produksi_hari_ini'), 'jadwal_produksi', ['Jadwal produksi hari ini', '%s aktif dari %s jadwal, target %s porsi', 'aktif', 'total', 'target_porsi']),
            self::baris(data_get($widget, 'porsi_target_vs_realisasi'), 'porsi_hari_ini', ['Porsi hari ini', '%s dari %s porsi (%s), %s diterima', 'realisasi', 'target', '%:capaian_persen', 'diterima']),
            is_array($titik) ? self::b('distribusi', 'Distribusi hari ini', sprintf('%s dari %s jadwal selesai, %s terlambat', self::n(array_sum(array_column($titik, 'jadwal_selesai'))), self::n(array_sum(array_column($titik, 'jumlah_jadwal'))), self::n(array_sum(array_column($titik, 'terlambat'))))) : null,
            self::baris(data_get($widget, 'mutu.hari_ini'), 'mutu_hari_ini', ['Mutu hari ini', '%s diperiksa, %s tidak layak, %s batch belum diperiksa', 'pemeriksaan', 'tidak_layak', 'batch_belum_diperiksa']),
            self::baris(data_get($widget, 'keluhan_terbuka'), 'keluhan_terbuka', ['Keluhan terbuka', '%s (%s kritis)', 'terbuka', 'kritis_terbuka']),
            self::stokKritis(data_get($widget, 'stok_kritis')),
            self::anggaran(data_get($widget, 'anggaran')),
            is_array($rekap) ? self::b('rekap_harian', 'Rekap harian', sprintf('%s, status kirim: %s', data_get($rekap, 'sudah_disusun') ? 'sudah disusun' : 'belum disusun', FormatLayar::label(data_get($rekap, 'status_kirim')))) : null,
        ];
    }

    /** @param array<string, mixed> $widget */
    private static function ahliGizi(array $widget): array
    {
        $menu = data_get($widget, 'menu_hari_ini');
        $biaya = data_get($widget, 'biaya_per_porsi');
        $khusus = data_get($widget, 'kebutuhan_khusus');
        $mutu = data_get($widget, 'hasil_mutu');
        $perStatus = is_array($menu) ? (data_get($menu, 'per_status') ?? []) : [];

        return [
            is_array($menu) ? self::b('menu_hari_ini', 'Menu hari ini', sprintf('%s menu (%s disetujui, %s masih draf)', self::n(data_get($menu, 'jumlah') ?? 0), self::n(AgregatDashboard::jumlahUntuk($perStatus, 'status', 'disetujui')), self::n(AgregatDashboard::jumlahUntuk($perStatus, 'status', 'draf')))) : null,
            self::baris(data_get($widget, 'gizi_vs_standar'), 'gizi_vs_standar', ['Kesesuaian gizi', '%s sesuai, %s tidak sesuai, %s tanpa standar', 'sesuai', 'tidak_sesuai', 'tanpa_standar']),
            is_array($biaya) ? self::b('biaya_per_porsi', 'Biaya per porsi rata-rata', sprintf('%s (%s menu belum ada biaya)', data_get($biaya, 'rata_rata') === null ? '-' : FormatLayar::rupiah(data_get($biaya, 'rata_rata')), self::n(data_get($biaya, 'menu_tanpa_biaya') ?? 0))) : null,
            is_array($khusus) ? self::b('kebutuhan_khusus', 'Penerima dengan catatan alergi', data_get($khusus, 'total') === null ? 'disamarkan (kelompok kecil)' : self::n(data_get($khusus, 'total'))) : null,
            self::baris($mutu, 'mutu_hari_ini', ['Mutu hari ini', '%s diperiksa, %s tidak layak', 'hari_ini.pemeriksaan', 'hari_ini.tidak_layak']),
            self::baris($mutu, 'mutu_layak_bulan', ['Persen layak bulan ini', '%s', '%:persen_layak_bulan']),
        ];
    }

    /** @param array<string, mixed> $widget */
    private static function akuntan(array $widget): array
    {
        $cair = data_get($widget, 'pencairan_vs_pengeluaran');
        $menunggu = data_get($widget, 'pengeluaran_menunggu');
        $terbesar = self::itemTerbesar(data_get($widget, 'serapan_per_kategori.items'));

        return [
            self::baris($cair, 'pencairan', ['Pencairan bulan ini', '%s', 'rp:pencairan']),
            self::baris($cair, 'pengeluaran', ['Pengeluaran disetujui bulan ini', '%s', 'rp:pengeluaran']),
            self::baris($cair, 'selisih', ['Selisih', '%s (serapan %s)', 'rp:selisih', '%:persen']),
            self::baris($menunggu, 'pengeluaran_menunggu', ['Menunggu persetujuan investor', '%s pengeluaran (%s)', 'pengeluaran.jumlah', 'rp:pengeluaran.nominal']),
            self::baris($menunggu, 'pembelian_menunggu', ['Pembelian menunggu verifikasi', '%s', 'pembelian_menunggu_verifikasi.jumlah']),
            self::buktiNota(data_get($widget, 'bukti_nota')),
            self::baris($terbesar, 'kategori_terbesar', ['Kategori pengeluaran terbesar', '%s (%s)', 'lbl:kategori', 'rp:nominal']),
        ];
    }

    /** @param array<string, mixed> $widget */
    private static function gudang(array $widget): array
    {
        $mutasi = data_get($widget, 'mutasi_hari_ini');
        $perJenis = is_array($mutasi) ? (data_get($mutasi, 'per_jenis') ?? []) : [];
        $kirim = data_get($widget, 'pengiriman_pemasok');

        return [
            self::baris(data_get($widget, 'stok_per_bahan'), 'jenis_bahan', ['Jenis bahan baku', '%s', 'total_bahan']),
            self::baris(data_get($widget, 'stok_di_bawah_minimum'), 'di_bawah_minimum', ['Stok di bawah minimum', '%s', 'jumlah']),
            self::baris(data_get($widget, 'stok_mendekati_kedaluwarsa'), 'kedaluwarsa', ['Kedaluwarsa', '%s sudah lewat, %s dalam %s hari', 'sudah_kedaluwarsa', 'akan_kedaluwarsa', 'hari_peringatan']),
            is_array($mutasi) ? self::b('mutasi_hari_ini', 'Mutasi stok hari ini', sprintf('%s (%s masuk, %s keluar, %s penyesuaian)', self::n(data_get($mutasi, 'total') ?? 0), self::n(AgregatDashboard::jumlahUntuk($perJenis, 'jenis', 'masuk')), self::n(AgregatDashboard::jumlahUntuk($perJenis, 'jenis', 'keluar')), self::n(AgregatDashboard::jumlahUntuk($perJenis, 'jenis', 'penyesuaian')))) : null,
            self::baris($kirim, 'penerimaan_pemasok', ['Penerimaan dari pemasok hari ini', '%s penerimaan dari %s pemasok', 'penerimaan_hari_ini', 'pemasok_hari_ini']),
            self::baris(data_get($kirim, 'pembelian'), 'pembelian_menunggu', ['Pembelian menunggu verifikasi', '%s', 'menunggu_verifikasi']),
        ];
    }

    /** @param array<string, mixed> $widget */
    private static function relawanDapur(array $widget): array
    {
        $menu = data_get($widget, 'menu_target_hari_ini');
        $log = data_get($widget, 'status_log_produksi');
        $tercatat = is_array($log) ? AgregatDashboard::jumlahLengkap(data_get($log, 'items') ?? [], (int) (data_get($log, 'jumlah_jadwal') ?? 0), 'realisasi_porsi') : null;

        return [
            self::baris($menu, 'jadwal_masak', ['Jadwal masak hari ini', '%s jadwal, target %s porsi', 'jumlah_jadwal', 'total_target_porsi']),
            self::baris($log, 'log_produksi', ['Log produksi hari ini', '%s sudah diisi, %s belum', 'sudah_ada_log', 'belum_ada_log']),
            self::baris(data_get($widget, 'checklist_mutu_belum_diisi'), 'checklist_mutu', ['Checklist mutu belum diisi', '%s', 'jumlah']),
            is_array($menu) ? self::b('status_jadwal', 'Status jadwal masak', AgregatDashboard::ringkasStatus(data_get($menu, 'items') ?? [], (int) (data_get($menu, 'jumlah_jadwal') ?? 0), 'status')) : null,
            $tercatat !== null ? self::b('porsi_tercatat', 'Porsi tercatat di log', self::n($tercatat)) : null,
        ];
    }

    /** @param array<string, mixed> $widget */
    private static function relawanDistribusi(array $widget): array
    {
        $rute = data_get($widget, 'rute_hari_ini');
        $kirim = data_get($widget, 'status_kirim');
        $armada = data_get($widget, 'armada_pengemudi');
        $armadaStatus = is_array($armada) ? (data_get($armada, 'armada_per_status') ?? []) : [];
        $porsi = is_array($rute) ? AgregatDashboard::jumlahLengkap(data_get($rute, 'items') ?? [], (int) (data_get($rute, 'jumlah_titik') ?? 0), 'jumlah_porsi') : null;

        return [
            self::baris($rute, 'titik_hari_ini', ['Titik tujuan hari ini', '%s', 'jumlah_titik']),
            is_array($kirim) ? self::b('status_kirim', 'Status pengiriman', self::ringkasKirim($kirim)) : null,
            self::baris(data_get($widget, 'bukti_belum_diunggah'), 'bukti_belum', ['Bukti serah terima belum diunggah', '%s', 'jumlah']),
            $porsi !== null ? self::b('porsi_dikirim', 'Porsi dijadwalkan dikirim hari ini', self::n($porsi)) : null,
            is_array($armada) ? self::b('armada', 'Armada', sprintf('%s tersedia, %s bertugas, %s servis', self::n(AgregatDashboard::jumlahUntuk($armadaStatus, 'status', 'tersedia')), self::n(AgregatDashboard::jumlahUntuk($armadaStatus, 'status', 'bertugas')), self::n(AgregatDashboard::jumlahUntuk($armadaStatus, 'status', 'servis')))) : null,
        ];
    }

    /** @param array<string, mixed> $widget */
    private static function admin(array $widget): array
    {
        $operasional = data_get($widget, 'operasional_lintas_sppg');

        return [
            self::baris($operasional, 'jumlah_sppg', ['SPPG dicakup', '%s', 'jumlah_sppg']),
            self::baris($operasional, 'porsi_hari_ini', ['Porsi hari ini', '%s dari %s (%s)', 'total.realisasi_porsi', 'total.target_porsi', '%:total.capaian_persen']),
            self::baris($operasional, 'distribusi', ['Distribusi hari ini', '%s dari %s jadwal selesai', 'total.distribusi_selesai', 'total.distribusi_jadwal']),
            self::baris($operasional, 'keluhan_terbuka', ['Keluhan terbuka', '%s (%s kritis)', 'total.keluhan_terbuka', 'total.keluhan_kritis']),
            self::baris($operasional, 'di_bawah_minimum', ['Stok di bawah minimum', '%s', 'total.stok_di_bawah_minimum']),
            self::baris(data_get($widget, 'pengguna_aktif_per_peran'), 'pengguna_aktif', ['Pengguna aktif', '%s', 'total_aktif']),
            self::baris(data_get($widget, 'login_gagal'), 'login_gagal', ['Login gagal hari ini', '%s gagal, %s akun terkunci saat ini', 'hari_ini.masuk_gagal', 'akun_terkunci_saat_ini']),
            self::baris(data_get($widget, 'draf_ai_tertunda'), 'draf_ai', ['Draf Agen AI menunggu konfirmasi', '%s', 'menunggu_konfirmasi']),
        ];
    }

    // ------------------------------------------------------------------ baris bersama

    private static function anggaran(mixed $anggaran): ?array
    {
        if (! is_array($anggaran)) {
            return null;
        }

        $ambang = (int) (data_get($anggaran, 'penanda.ambang_peringatan_persen') ?? 80);
        $status = match (data_get($anggaran, 'status')) {
            'belum_ada_anggaran' => 'belum ada anggaran',
            'peringatan' => "PERINGATAN: mencapai {$ambang}%",
            'habis' => 'HABIS: mencapai 100%',
            'melampaui' => 'MELAMPAUI anggaran',
            default => 'aman',
        };

        return self::b('anggaran', 'Serapan anggaran bulan ini', sprintf(
            '%s dari %s (%s), %s',
            FormatLayar::rupiah(data_get($anggaran, 'terpakai') ?? 0),
            FormatLayar::rupiah(data_get($anggaran, 'anggaran') ?? 0),
            self::persen(data_get($anggaran, 'persen')),
            $status,
        ));
    }

    private static function stokKritis(mixed $stok): ?array
    {
        return self::baris($stok, 'stok_kritis', ['Stok kritis', '%s di bawah minimum, %s sudah kedaluwarsa, %s segera kedaluwarsa', 'di_bawah_minimum', 'sudah_kedaluwarsa', 'akan_kedaluwarsa']);
    }

    private static function buktiNota(mixed $bukti): ?array
    {
        return self::baris($bukti, 'bukti_nota', ['Pengeluaran tanpa bukti nota', '%s dari %s (%s)', 'bukti_belum_ada.jumlah', 'pengeluaran_dihitung', '%:persen_bukti_belum_ada']);
    }

    // ------------------------------------------------------------------ pembantu

    /**
     * Format satu baris dari sumber array. `$spec = [label, template, ...kolom]` dengan prefiks kolom:
     * `'path'` / `'n:path'` (angka), `'rp:path'` (rupiah), `'%:path'` (persen), `'lbl:path'` (label).
     *
     * @param  array{0: string, 1: string, 2?: string, 3?: string, 4?: string, 5?: string}  $spec
     * @return array{kunci: string, label: string, nilai: string}|null
     */
    private static function baris(mixed $sumber, string $kunci, array $spec): ?array
    {
        if (! is_array($sumber)) {
            return null;
        }

        [$label, $template] = $spec;
        $kolom = array_slice($spec, 2);

        $argumen = array_map(function (string $field) use ($sumber): string {
            [$jenis, $jalur] = str_contains($field, ':') ? explode(':', $field, 2) : ['n', $field];
            $nilai = data_get($sumber, $jalur);

            return match ($jenis) {
                'rp' => FormatLayar::rupiah($nilai ?? 0),
                '%' => self::persen($nilai),
                'lbl' => FormatLayar::label($nilai),
                default => self::n($nilai ?? 0),
            };
        }, $kolom);

        return self::b($kunci, $label, vsprintf($template, $argumen));
    }

    /** @return array<string, mixed>|null */
    private static function itemTerbesar(mixed $kategori): ?array
    {
        $terbesar = null;

        foreach (is_array($kategori) ? $kategori : [] as $item) {
            if ((data_get($item, 'nominal') ?? 0) > (data_get($terbesar, 'nominal') ?? 0)) {
                $terbesar = $item;
            }
        }

        return is_array($terbesar) ? $terbesar : null;
    }

    /** @param array<string, mixed> $kirim */
    private static function ringkasKirim(array $kirim): string
    {
        $status = [];
        $daftar = data_get($kirim, 'per_status');

        foreach (is_array($daftar) ? $daftar : [] as $item) {
            $jumlah = data_get($item, 'jumlah') ?? 0;
            if ($jumlah > 0) {
                $status[] = self::n($jumlah).' '.mb_strtolower(FormatLayar::label(data_get($item, 'status')));
            }
        }

        return $status === [] ? 'belum ada pengiriman' : implode(', ', $status);
    }

    /** @return array{kunci: string, label: string, nilai: string} */
    private static function b(string $kunci, string $label, string|int|float $nilai): array
    {
        return ['kunci' => $kunci, 'label' => $label, 'nilai' => (string) $nilai];
    }

    private static function n(mixed $nilai): string
    {
        return FormatLayar::angka($nilai);
    }

    private static function persen(mixed $nilai): string
    {
        return $nilai === null ? '-' : FormatLayar::angka($nilai, 1).'%';
    }
}
