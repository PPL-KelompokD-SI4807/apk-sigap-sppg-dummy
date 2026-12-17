<?php

namespace App\Services\Ai\Referensi;

use App\Models\Armada;
use App\Models\BahanBaku;
use App\Models\Menu;
use App\Models\Pemasok;
use App\Models\TitikLayanan;
use Illuminate\Database\Eloquent\Model;

/**
 * Konfigurasi satu jenis data master yang dapat dirujuk dengan NAMA oleh tool tulis Agen AI (ResolverReferensi).
 * Satu definisi per jenis: model, kolom nama yang dicocokkan, kolom satuan (opsional, ditampilkan di pilihan),
 * kolom SPPG untuk isolasi tenant, dan slug modul RBAC yang hak BACA-nya (R) wajib dimiliki pengguna.
 *
 * Tidak memuat jenis berisi nama orang (pengemudi, penerima manfaat, pengguna): nama orang tidak pernah
 * dikembalikan utuh ke LLM (UU PDP; lihat CatalogDefinitions::$initials).
 */
final class JenisReferensi
{
    /**
     * @param  class-string<Model>  $model
     * @param  string|null  $toolBuat  tool draf untuk menambah data master ini (ditawarkan saat nama tidak ditemukan)
     */
    public readonly string $kunci;

    public readonly string $label;

    public readonly string $model;

    public readonly string $kolomNama;

    public readonly ?string $kolomSatuan;

    public readonly string $modul;

    public readonly string $kolomSppg;

    public readonly ?string $toolBuat;

    /**
     * @param  array{kunci:string, label:string, model:class-string<Model>, kolomNama:string, kolomSatuan:?string, modul:string, kolomSppg?:string, toolBuat?:?string}  $data
     */
    public function __construct(array $data)
    {
        $this->kunci = $data['kunci'];
        $this->label = $data['label'];
        $this->model = $data['model'];
        $this->kolomNama = $data['kolomNama'];
        $this->kolomSatuan = $data['kolomSatuan'];
        $this->modul = $data['modul'];
        $this->kolomSppg = $data['kolomSppg'] ?? 'sppg_id';
        $this->toolBuat = $data['toolBuat'] ?? null;
    }

    /** @return array<string, self> */
    public static function semua(): array
    {
        return [
            'bahan_baku' => new self(['kunci' => 'bahan_baku', 'label' => 'bahan baku', 'model' => BahanBaku::class, 'kolomNama' => 'nama', 'kolomSatuan' => 'satuan', 'modul' => 'bahan-baku', 'toolBuat' => 'buat_bahan_baku']),
            'pemasok' => new self(['kunci' => 'pemasok', 'label' => 'pemasok', 'model' => Pemasok::class, 'kolomNama' => 'nama', 'kolomSatuan' => null, 'modul' => 'pemasok', 'toolBuat' => 'buat_pemasok']),
            'titik_layanan' => new self(['kunci' => 'titik_layanan', 'label' => 'titik layanan', 'model' => TitikLayanan::class, 'kolomNama' => 'nama', 'kolomSatuan' => null, 'modul' => 'titik-layanan', 'toolBuat' => 'buat_titik_layanan']),
            'menu' => new self(['kunci' => 'menu', 'label' => 'menu', 'model' => Menu::class, 'kolomNama' => 'nama_menu', 'kolomSatuan' => null, 'modul' => 'menu-gizi', 'toolBuat' => 'buat_menu']),
            'armada' => new self(['kunci' => 'armada', 'label' => 'armada', 'model' => Armada::class, 'kolomNama' => 'plat_nomor', 'kolomSatuan' => null, 'modul' => 'armada', 'toolBuat' => 'buat_armada']),
        ];
    }

    public static function dari(mixed $kunci): ?self
    {
        return is_string($kunci) ? (self::semua()[$kunci] ?? null) : null;
    }

    public static function bahanBaku(): self
    {
        return self::semua()['bahan_baku'];
    }

    /** Kolom yang dimuat query resolusi selain kunci model: nama dan satuan bila ada. */
    public function kolomDasar(): array
    {
        return array_values(array_filter([$this->kolomNama, $this->kolomSatuan]));
    }

    /** Kolom nama terqualifikasi dan terutip untuk klausa LOWER(...) pada query resolusi. */
    public function namaTerkutip(): string
    {
        $modelClass = $this->model;
        $model = new $modelClass;
        $grammar = $model->getConnection()->getQueryGrammar();

        return $grammar->wrap($model->qualifyColumn($this->kolomNama));
    }
}
