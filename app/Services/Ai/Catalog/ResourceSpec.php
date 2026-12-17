<?php

namespace App\Services\Ai\Catalog;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Foundation\Http\FormRequest;
use InvalidArgumentException;

/**
 * Definisi deklaratif satu sumber daya untuk tool Agen AI generik (satu definisi per sumber daya,
 * lihat CatalogDefinitions). ToolCatalog membangun tool cari/buat/ubah/hapus darinya: tool baca
 * memakai kolom di bawah (ringkas), tool tulis menurunkan skema argumen dari Form Request.
 *
 * Kolom list/detail berisi nama kolom, atau alias yang menunjuk kolom, atau alias yang menunjuk
 * jalur relasi (relasi.kolom, di-eager-load; kolom sensitif ditolak RecordPresenter).
 *
 * Definisi diberikan sebagai satu array agar definisi katalog tetap terbaca sebagai data dan
 * kunci yang salah ketik ditolak saat dibangun, bukan diam-diam diabaikan.
 */
final class ResourceSpec
{
    public readonly string $key;

    public readonly string $module;

    public readonly string $label;

    /** @var class-string<Model> */
    public readonly string $model;

    /** @var list<string> huruf aksi yang dibangun otomatis: R, C, U, D */
    public readonly array $actions;

    /** @var list<string> kolom pencarian (boleh jalur relasi.kolom) */
    public readonly array $search;

    /** @var array<int|string, string> */
    public readonly array $list;

    /** @var array<int|string, string> kolom tambahan saat melihat satu data (argumen id) */
    public readonly array $detail;

    /** @var array<string, array<string, mixed>> nama filter beserta type/enum/column/scope/description */
    public readonly array $filters;

    /** Kolom tanggal untuk filter dari/sampai. */
    public readonly ?string $date;

    /** @var list<array{0: string, 1: string}> */
    public readonly array $order;

    /** @var list<string> kolom nominal rupiah (dikembalikan integer) */
    public readonly array $rupiah;

    /** Kolom SPPG untuk pembatasan eksplisit (selain SppgScope). */
    public readonly string $scopeColumn;

    /** @var class-string<FormRequest>|null */
    public readonly ?string $store;

    /** @var class-string<FormRequest>|null */
    public readonly ?string $update;

    public readonly ?string $routeParameter;

    /** @var list<string> nama tool yang sudah ditulis sebagai kelas sendiri */
    public readonly array $skip;

    /** Penanda sub-modul pada draf bila slug modul dipakai lebih dari satu sumber daya. */
    public readonly ?string $marker;

    /** Sub-jenis unit relawan (config rbac unit_rules), mis. produksi. */
    public readonly ?string $jenis;

    /** @var array<string, string> deskripsi kolom form untuk LLM */
    public readonly array $hints;

    /** @var list<string> kolom form yang tidak ditawarkan ke LLM */
    public readonly array $exclude;

    /** @var list<string> kolom hasil yang disajikan sebagai inisial (nama orang; UU PDP) */
    public readonly array $initials;

    /** @var list<string> kolom teks bebas yang dapat memuat data pribadi; disamarkan sebelum ke LLM */
    public readonly array $personalText;

    /**
     * Record memakai kunci optimistik versi: draf ubah menyalin versi record target saat draf
     * dibuat (diisi server, bukan LLM) sehingga konfirmasi draf basi ditolak 409.
     */
    public readonly bool $berversi;

    /**
     * Awalan nama rute REST agar draf dapat dijalankan dari tombol konfirmasi Bot (sub-request
     * internal); null berarti hanya Mini App.
     */
    public readonly ?string $rute;

    /** Aksi tulis memerlukan foto/nota/berkas: dari chat hanya Ubah (Mini App). */
    public readonly bool $berkas;

    /** @var class-string<CatalogWriteTool>|null subkelas tool buat/ubah khusus sumber daya ini */
    public readonly ?string $kelasTulis;

    /** Nilai bawaan kunci opsional definisi katalog. */
    private const BAWAAN = [
        'actions' => ['R', 'C', 'U', 'D'],
        'search' => [],
        'list' => [],
        'detail' => [],
        'filters' => [],
        'date' => null,
        'order' => [['id', 'desc']],
        'rupiah' => [],
        'scopeColumn' => 'sppg_id',
        'store' => null,
        'update' => null,
        'routeParameter' => null,
        'skip' => [],
        'marker' => null,
        'jenis' => null,
        'hints' => [],
        'exclude' => [],
        'initials' => [],
        'personalText' => [],
        'berversi' => false,
        'rute' => null,
        'berkas' => false,
        'kelasTulis' => null,
    ];

    /** Kunci wajib: akhiran nama tool, slug modul, label bahasa Indonesia, dan kelas model. */
    private const WAJIB = ['key', 'module', 'label', 'model'];

    /**
     * @param  array<string, mixed>  $definisi  kunci sesuai properti kelas ini (lihat CatalogDefinitions)
     */
    public function __construct(array $definisi)
    {
        $nilai = array_merge(self::BAWAAN, $definisi);

        foreach (self::WAJIB as $kunci) {
            if (! is_string($nilai[$kunci] ?? null) || $nilai[$kunci] === '') {
                throw new InvalidArgumentException("Definisi ResourceSpec wajib memuat {$kunci}.");
            }
        }

        foreach ($nilai as $kunci => $isi) {
            if (! property_exists($this, (string) $kunci)) {
                throw new InvalidArgumentException("Kunci definisi ResourceSpec tidak dikenal: {$kunci}.");
            }

            $this->$kunci = $isi;
        }
    }

    public function toolName(string $letter): string
    {
        return match ($letter) {
            'R' => 'cari_'.$this->key,
            'C' => 'buat_'.$this->key,
            'U' => 'ubah_'.$this->key,
            'D' => 'hapus_'.$this->key,
        };
    }
}
