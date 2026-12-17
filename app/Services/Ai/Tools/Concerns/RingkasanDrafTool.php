<?php

namespace App\Services\Ai\Tools\Concerns;

use App\Models\AiDraft;
use App\Models\User;
use App\Services\Ai\Eksekusi\RingkasanDraf;
use Illuminate\Database\Eloquent\Model;

/**
 * Penyajian draf tool tulis untuk manusia (bagian WriteDraftTool): label sumber daya, ringkasan
 * konfirmasi dari payload tersimpan, satu kalimat ringkasan untuk balasan chat, nama target,
 * dan teks satu baris yang aman ditampilkan. Dipakai di dalam ActingUser::run; tidak pernah
 * menampilkan id internal pada kalimat chat dan kolom tersembunyi disamarkan.
 *
 * Memakai properti dan hook kelas pemakai: $action, $module, findTarget().
 */
trait RingkasanDrafTool
{
    /** Label singkat sumber daya untuk ringkasan ("pemasok", "titik layanan"). */
    protected function labelSumberDaya(): string
    {
        return (string) config("rbac.modules.{$this->module}.label", $this->module);
    }

    /**
     * Ringkasan konfirmasi dari payload draf TERSIMPAN + nama target dari basis data (dipanggil di dalam
     * ActingUser::run). Bawaan: daftar kolom payload "Kolom: nilai" (teks polos, dipotong).
     */
    public function ringkasan(User $user, AiDraft $draft): RingkasanDraf
    {
        $judul = match ($this->action) {
            'U' => 'Ubah '.$this->labelSumberDaya(),
            'D' => 'Hapus '.$this->labelSumberDaya(),
            default => 'Buat '.$this->labelSumberDaya(),
        };

        $target = null;

        if ($draft->target_id !== null) {
            $record = $this->findTarget($user, (int) $draft->target_id);
            $target = $record === null ? '#'.(int) $draft->target_id.' (tidak ditemukan)' : $this->namaTarget($record);
        }

        return new RingkasanDraf($judul, $this->barisRingkasan($draft), $target, $this->action === 'D' ? 'Data akan dihapus.' : null);
    }

    /** @return list<string> baris "Kolom: nilai" payload draf (maks 12, kolom internal/tersembunyi disaring) */
    private function barisRingkasan(AiDraft $draft): array
    {
        $baris = [];

        foreach ((array) $draft->payload as $kunci => $nilai) {
            if (! is_string($kunci) || str_starts_with($kunci, '_') || in_array($kunci, ['versi', 'ai_draft_id'], true) || count($baris) >= 12) {
                continue;
            }

            $baris[] = self::labelKolom($kunci).': '.(in_array($kunci, $this->kolomTersembunyi(), true) && is_string($nilai)
                ? '(tidak ditampilkan di chat, '.mb_strlen($nilai).' karakter)'
                : self::nilaiTeks($nilai));
        }

        return $baris;
    }

    /**
     * Satu kalimat ringkasan draf untuk balasan chat Agen AI (dibangun SERVER, dipanggil di dalam ActingUser::run),
     * TANPA id internal dan skor keyakinan. Bawaan: jenis aksi + label sumber daya (+ nama target tanpa "#id").
     * Subkelas boleh menambah isian penting (mis. pembelian: bahan, jumlah, harga, total, pemasok).
     */
    public function kalimatDraf(User $user, AiDraft $draft): string
    {
        $label = self::satuBaris($this->labelSumberDaya(), 60);
        $teks = match ($this->action) {
            'U' => 'Draf ubah '.$label,
            'D' => 'Draf hapus '.$label,
            default => 'Draf '.$label.' baru',
        };
        $target = $draft->target_id === null ? null : $this->ringkasan($user, $draft)->target;
        $target = $target === null ? '' : trim((string) preg_replace('/\s*\(#\d+\)\s*$/u', '', $target));

        if ($target !== '' && preg_match('/#\d+/u', $target) !== 1) {
            $teks .= ': '.self::satuBaris($target, 80);
        }

        return $teks;
    }

    /** Kolom teks bebas yang dapat memuat data pribadi: tidak ditampilkan di ringkasan chat. */
    protected function kolomTersembunyi(): array
    {
        return [];
    }

    /** Nama tampilan record target (dari basis data). */
    protected function namaTarget(Model $record): string
    {
        foreach (['nama', 'name', 'nama_menu', 'plat_nomor', 'kode'] as $kolom) {
            $nilai = $record->getAttribute($kolom);

            if (is_string($nilai) && self::satuBaris($nilai) !== '') {
                return self::satuBaris($nilai, 80).' (#'.$record->getKey().')';
            }
        }

        return '#'.$record->getKey();
    }

    private static function labelKolom(string $kunci): string
    {
        $teks = str_replace('_', ' ', preg_replace('/_id$/', '', $kunci) ?? $kunci);

        return mb_strtoupper(mb_substr($teks, 0, 1)).mb_substr($teks, 1);
    }

    private static function nilaiTeks(mixed $nilai): string
    {
        $teks = match (true) {
            $nilai === null => '-',
            is_bool($nilai) => $nilai ? 'Ya' : 'Tidak',
            is_scalar($nilai) => (string) $nilai,
            default => (string) json_encode($nilai, JSON_UNESCAPED_UNICODE),
        };

        return self::satuBaris($teks, 120);
    }

    /**
     * Teks tampilan SATU baris: karakter kontrol/format (baris baru, tab, RLO/LRO dan kendali bidi lain, zero-width) dan
     * spasi beruntun menjadi satu spasi, lalu dipotong. Mencegah nilai dari DB/model memalsukan baris layar konfirmasi.
     */
    public static function satuBaris(string $teks, int $maks = 200): string
    {
        $teks = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $teks));

        return mb_strlen($teks) > $maks ? rtrim(mb_substr($teks, 0, $maks - 1)).'…' : $teks;
    }
}
