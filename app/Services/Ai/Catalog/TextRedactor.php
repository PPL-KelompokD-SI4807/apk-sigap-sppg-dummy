<?php

namespace App\Services\Ai\Catalog;

use Illuminate\Container\Container;
use Throwable;

/**
 * Normalisasi karakter tak terlihat dan penyamaran kontak/nama orang pada teks bebas sebelum dikirim ke LLM.
 * Semua langkah bersifat fail-closed: bila PCRE gagal, mengembalikan REDACTED (atau null pada *OrNull).
 */
final class TextRedactor
{
    /** Penanda pengganti data kontak/angka panjang pada teks bebas yang disamarkan. */
    public const REDACTED = '[disamarkan]';

    /** Nama kolom/alias/jalur yang tidak pernah disajikan ke LLM (NFR-12, UU PDP). */
    public const KOLOM_TERLARANG = '/(no_sim|telegram|chat_id|token|password|secret|(^|_)nik($|_)|(^|[._])path$|^path|hash|phone|telepon|no_hp|kontak|api_key|remember|lampiran|foto|berkas|latitude|longitude|catatan_alergi)/i';

    /** Batas bawaan panjang teks yang disajikan ke LLM. */
    public const MAKS_TEKS = 200;

    /**
     * Penanda bahwa deret kata berhuruf awal kapital sesudahnya adalah nama orang (sapaan, peran, kontak), mis.
     * "Bu Sartika", "kontak Budi", "a.n. Rina". Dicocokkan tanpa membedakan huruf besar/kecil.
     */
    private const PENANDA_ORANG = [
        'ibu', 'bu', 'bapak', 'pak', 'bpk', 'kak', 'kakak', 'adik', 'adek', 'dik', 'dek', 'saudara', 'saudari', 'sdr', 'sdri',
        'sdra', 'mas', 'mbak', 'mba', 'teh', 'kang', 'bang', 'abang', 'om', 'tante', 'nenek', 'kakek', 'ustadz', 'ustaz',
        'ustadzah', 'ustazah', 'bunda', 'ayah', 'mama', 'papa', 'wali', 'siswa', 'siswi', 'murid', 'anak', 'ananda', 'guru',
        'pengemudi', 'sopir', 'supir', 'driver', 'petugas', 'relawan', 'pic', 'kontak', 'hubungi', 'yth', 'kepada', 'dr', 'drg',
        'bidan', 'perawat', 'pelapor', 'penerima', 'namanya', 'atas nama', 'a.n', 'an',
    ];

    /** Penanda yang juga lazim sebagai nama depan: ikut menjadi inisial bila berhuruf awal kapital ("Ananda Rizky"). */
    private const PENANDA_NAMA = ['ananda'];

    /**
     * Kata berhuruf awal kapital yang BUKAN nama orang dan tetap ditampilkan utuh (huruf kecil dibandingkan):
     * kata umum pembuka kalimat keluhan, sapaan/peran, nama hari/bulan, dan singkatan lembaga.
     */
    private const KATA_UMUM = [
        'ada', 'anak', 'saya', 'kami', 'kita', 'mereka', 'dia', 'beliau', 'kemarin', 'tadi', 'hari', 'ini', 'itu', 'pagi', 'siang', 'sore',
        'malam', 'nasi', 'sayur', 'sayuran', 'lauk', 'buah', 'susu', 'roti', 'telur', 'ayam', 'ikan', 'tahu', 'tempe', 'daging', 'sambal',
        'kuah', 'sup', 'air', 'minum', 'minuman', 'makanan', 'makan', 'menu', 'porsi', 'rasa', 'rasanya', 'bau', 'aroma', 'basi', 'mentah',
        'dingin', 'panas', 'asin', 'hambar', 'pedas', 'keras', 'lembek', 'kurang', 'terlalu', 'tidak', 'belum', 'sudah', 'masih', 'mohon',
        'tolong', 'terima', 'kasih', 'ibu', 'bapak', 'pak', 'bu', 'kak', 'adik', 'siswa', 'siswi', 'murid', 'guru', 'kepala', 'sekolah',
        'kelas', 'orang', 'tua', 'wali', 'petugas', 'relawan', 'sopir', 'pengemudi', 'mobil', 'kendaraan', 'terlambat', 'telat', 'jam',
        'wadah', 'ompreng', 'kotak', 'tempat', 'beberapa', 'banyak', 'sedikit', 'semua', 'sebagian', 'ditemukan', 'terdapat', 'keluhan',
        'laporan', 'mual', 'muntah', 'sakit', 'perut', 'pusing', 'diare', 'gatal', 'dan', 'atau', 'karena', 'setelah', 'sebelum', 'saat',
        'ketika', 'namun', 'tetapi', 'tapi', 'juga', 'lalu', 'kemudian', 'pada', 'di', 'ke', 'dari', 'untuk', 'dengan', 'yang', 'agar',
        'supaya', 'harap', 'segera', 'perlu', 'bisa', 'dapat', 'mau', 'akan', 'senin', 'selasa', 'rabu', 'kamis', 'jumat', 'sabtu',
        'minggu', 'januari', 'februari', 'maret', 'april', 'mei', 'juni', 'juli', 'agustus', 'september', 'oktober', 'november',
        'desember', 'sd', 'sdn', 'smp', 'smpn', 'sma', 'sman', 'smk', 'smkn', 'mi', 'min', 'mts', 'mtsn', 'ma', 'man', 'tk', 'paud',
        'kb', 'posyandu', 'puskesmas', 'uks', 'mbg', 'sppg', 'bgn', 'rt', 'rw', 'ok', 'wib', 'rp', 'no',
        // Pembuka kalimat umum uraian pengeluaran, catatan pencairan/bukti distribusi/rekap (bukan nama orang;
        // kata yang juga lazim sebagai nama, mis. "Dana", sengaja TIDAK dimasukkan agar tetap menjadi inisial).
        'beli', 'belanja', 'pembelian', 'bayar', 'pembayaran', 'biaya', 'sewa', 'gaji', 'honor', 'insentif', 'upah',
        'transport', 'transportasi', 'bensin', 'solar', 'gas', 'elpiji', 'listrik', 'beras', 'minyak', 'gula', 'garam',
        'bumbu', 'operasional', 'pencairan', 'termin', 'tahap', 'periode', 'distribusi', 'diterima', 'selisih', 'lancar',
        'stok', 'gudang', 'dapur', 'servis', 'perbaikan',
    ];

    /**
     * Pengganti \d pada pola penyamaran NIK/HP: mencakup digit non-Nd (superskrip, berlingkar, berkurung, dingbat).
     */
    private const ANGKA = '[\d\x{00B2}\x{00B3}\x{00B9}\x{2070}\x{2074}-\x{2079}\x{2080}-\x{2089}\x{2460}-\x{249B}\x{24EA}\x{24F5}-\x{24FF}\x{2776}-\x{2793}]';

    /** Pemisah antar digit selain spasi, titik, dan \p{Pd}. */
    private const PEMISAH_LAIN = '\p{Pc}\x{2212}\x{00B7}\x{2022}\x{2219}\x{22C5}\x{2027}\x{2024}\x{2E31}\x{FE52}\x{30FB}\x{FF65}\x{066B}\x{066C}';

    /** Nominal rupiah berformat ribuan (Rp 1.000 s.d. Rp 99.999.999) yang tetap utuh pada teks bebas. */
    private const RUPIAH = '(?<!\d)(?<!\d[\s.\x{FF0E}\p{Pd}])(?i:\bRp\.?)\s?[1-9](?:[0-9]{0,2}[.\x{FF0E}][0-9]{3}|[0-9]?[.\x{FF0E}][0-9]{3}[.\x{FF0E}][0-9]{3})(?![\s.\x{FF0E}\p{Pd}]?\d)';

    public static function redactPersonal(string $value, ?KamusNamaOrang $kamus = null): string
    {
        $kamus ??= self::kamusAktif();
        $teks = self::redactContactOrNull($value);

        if ($teks === null) {
            return self::REDACTED;
        }

        if ($kamus === null || ! $kamus->tersedia()) {
            return self::maskCapitalWords($teks, null) ?? self::REDACTED;
        }

        $teks = preg_replace_callback(
            self::polaPenanda(),
            fn (array $cocok): string => self::samarkanPenanda($cocok['penanda']).$cocok['pemisah'].self::samarkanDeret($cocok['deret']),
            $teks,
        );

        return ($teks === null ? null : self::maskCapitalWords($teks, $kamus)) ?? self::REDACTED;
    }

    public static function redactContact(string $value): string
    {
        return self::redactContactOrNull($value) ?? self::REDACTED;
    }

    /** Teks aman: tanpa karakter kontrol/tak terlihat & penanda blok data palsu, spasi dirapikan, dipotong. */
    public static function teksAman(string $value, int $max = self::MAKS_TEKS): string
    {
        $teks = self::normalizeInvisible($value);
        $teks = $teks === null ? null : preg_replace('/<\s*\/?\s*(?:data_pengguna|hasil_tool)[^>]*>/iu', '', $teks);
        $teks = $teks === null ? null : preg_replace('/\s+/u', ' ', $teks);

        // Fail-closed: kegagalan PCRE menghasilkan string kosong, bukan teks mentah.
        if ($teks === null) {
            return '';
        }

        $teks = trim($teks);

        return mb_strlen($teks) > $max ? rtrim(mb_substr($teks, 0, $max)).'…' : $teks;
    }

    public static function kataUmum(string $kata): bool
    {
        return in_array(mb_strtolower($kata), self::KATA_UMUM, true);
    }

    /**
     * Normalisasi sebelum pencocokan pola (R06a-S-05): buang UTF-8 rusak, karakter format/kontrol tak terlihat,
     * tanda kombinasi yatim, dan ubah pemisah Unicode menjadi spasi biasa. Null bila PCRE gagal.
     */
    public static function normalizeInvisible(string $value): ?string
    {
        if (! mb_check_encoding($value, 'UTF-8')) {
            if (preg_match_all('/[\x00-\x7F]|[\xC2-\xDF][\x80-\xBF]|\xE0[\xA0-\xBF][\x80-\xBF]|[\xE1-\xEC\xEE\xEF][\x80-\xBF]{2}|\xED[\x80-\x9F][\x80-\xBF]|\xF0[\x90-\xBF][\x80-\xBF]{2}|[\xF1-\xF3][\x80-\xBF]{3}|\xF4[\x80-\x8F][\x80-\xBF]{2}/', $value, $cocok) === false) {
                return null;
            }

            $value = implode('', $cocok[0]);
        }

        $value = preg_replace('/[\p{Cf}\x{034F}\x{180E}\x{FE00}-\x{FE0F}]|(?![\t\n\r])\p{Cc}/u', '', $value);
        $value = $value === null ? null : preg_replace('/(?<![\p{L}\p{M}])\p{M}+/u', '', $value);

        return $value === null ? null : preg_replace('/[\p{Z}\x{115F}\x{1160}\x{3164}\x{FFA0}\x{2800}]/u', ' ', $value);
    }

    private static function maskCapitalWords(string $teks, ?KamusNamaOrang $kamus): ?string
    {
        return preg_replace_callback('/\b\p{Lu}[\p{L}\'’]*/u', function (array $cocok) use ($kamus): string {
            $kata = $cocok[0];
            $bukanUmum = ! in_array(mb_strtolower($kata), self::KATA_UMUM, true);
            $samarkan = $bukanUmum && ($kamus === null || $kamus->memuat($kata));

            return $samarkan ? mb_substr($kata, 0, 1).'.' : $kata;
        }, $teks);
    }

    private static function kamusAktif(): ?KamusNamaOrang
    {
        try {
            $app = Container::getInstance();

            return $app->bound(KamusNamaOrang::class) ? $app->make(KamusNamaOrang::class) : null;
        } catch (Throwable) {
            return null;
        }
    }

    private static function samarkanPenanda(string $penanda): string
    {
        return in_array(mb_strtolower($penanda), self::PENANDA_NAMA, true) && preg_match('/^\p{Lu}/u', $penanda) === 1
            ? mb_substr($penanda, 0, 1).'.'
            : $penanda;
    }

    private static function polaPenanda(): string
    {
        $penanda = self::PENANDA_ORANG;
        usort($penanda, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $alternatif = implode('|', array_map(fn (string $label) => str_replace(' ', '\s', preg_quote($label, '/')), $penanda));

        return '/(?<![\p{L}\p{N}.])(?<penanda>(?i:'.$alternatif.'))(?<pemisah>\.?\s)(?<deret>\p{Lu}[\p{L}\'’]*(?:\.?\s\p{Lu}[\p{L}\'’]*){0,5})/u';
    }

    private static function samarkanDeret(string $deret): string
    {
        $bagian = preg_split('/(\.?\s)/u', $deret, -1, PREG_SPLIT_DELIM_CAPTURE) ?: [$deret];

        foreach ($bagian as $i => $kata) {
            if ($i % 2 === 1) {
                continue;
            }

            $kecil = mb_strtolower($kata);
            if (in_array($kecil, self::PENANDA_ORANG, true)) {
                $bagian[$i] = self::samarkanPenanda($kata);

                continue;
            }
            if (in_array($kecil, self::KATA_UMUM, true)) {
                break;
            }

            $bagian[$i] = mb_substr($kata, 0, 1).'.';
        }

        return implode('', $bagian);
    }

    private static function redactContactOrNull(string $value): ?string
    {
        $teks = self::normalizeInvisible($value);
        $teks = $teks === null ? null : preg_replace('/\s+/u', ' ', $teks);
        $teks = $teks === null ? null : preg_replace('/[\p{L}\p{N}._%+\-]+[@\x{FF20}][\p{L}\p{N}.\-]+\.\p{L}{2,}/u', self::REDACTED, $teks);
        $teks = $teks === null ? null : preg_replace('#\b(?:https?://|www\.)\S+#iu', self::REDACTED, $teks);

        $samarkan = fn (array $cocok): string => ($cocok['rp'] ?? '') !== '' ? $cocok[0] : self::REDACTED;
        $teks = $teks === null ? null : preg_replace_callback('/(?<rp>'.self::RUPIAH.')|[+\x{FF0B}]?'.self::ANGKA.'(?:[\s.\x{FF0E}\p{Pd}'.self::PEMISAH_LAIN.']?'.self::ANGKA.'){5,}/u', $samarkan, $teks);

        return $teks === null ? null : preg_replace_callback('/(?<rp>'.self::RUPIAH.')|[+\x{FF0B}]?'.self::ANGKA.'(?:\s?[.\x{FF0E}\p{Pd}'.self::PEMISAH_LAIN.']?\s?'.self::ANGKA.'){9,}/u', $samarkan, $teks);
    }
}
