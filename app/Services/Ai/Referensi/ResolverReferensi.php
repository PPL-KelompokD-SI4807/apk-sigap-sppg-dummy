<?php

namespace App\Services\Ai\Referensi;

use App\Enums\Role;
use App\Models\User;
use App\Support\Rbac;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Gate;

/**
 * Memetakan rujukan NAMA (atau ID) dari pengguna/LLM ke satu data master milik SPPG pengguna, di SERVER (bukan oleh
 * LLM). Dipakai tool tulis Agen AI (mis. komposisi bahan pada buat_menu/ubah_menu) agar pengguna tidak pernah
 * diminta menyebut ID.
 *
 * Keamanan:
 * - Hanya bila pengguna berhak MEMBACA jenis data itu (Rbac huruf R, bukan "*" data sendiri, + Policy viewAny) dan
 *   punya SPPG (users.sppg_id; Admin lintas SPPG / Investor / tanpa SPPG = ditolak, fail closed).
 * - Query selalu dibatasi kolom SPPG = users.sppg_id (selain SppgScope); data terhapus (soft delete) tidak ikut.
 *   ID dari LLM (hanya bila nama tidak disebut) dicek dengan batasan yang sama: ID milik SPPG lain = "tidak ada".
 * - Nama = DATA: hanya parameter terikat (binding), karakter LIKE (! % _) di-escape dengan ESCAPE '!' sehingga
 *   %, _, dan \ dicocokkan apa adanya. Nama dinormalisasi (karakter kontrol dibuang, spasi dirapikan) dan dibatasi
 *   MAKS_PANJANG karakter. Nama hasil dari basis data diratakan satu baris + dipotong (KandidatReferensi).
 *
 * Urutan cocok: sama persis (tanpa beda huruf besar) -> awalan -> mengandung. Tingkat pertama yang menghasilkan data
 * menentukan: 1 = tepat, >1 = ambigu (maks MAKS_PILIHAN pilihan, tidak pernah menebak), 0 di semua tingkat = tidak ada.
 *
 * Penjagaan nama yang "dilengkapi" LLM (bug "bahan ay" -> Ayam): bila teks pesan pengguna diketahui dan nama yang
 * dikirim LLM TIDAK tertulis di teks itu, kecocokan sama persis tunggal tidak langsung dipakai; bila nama itu juga
 * awalan >1 data (mis. "ayam" -> Ayam, Ayam Fillet) hasilnya ambigu (pilihan), bukan tebakan. ID tanpa nama yang tidak
 * tertulis di teks pengguna dianggap karangan LLM (tidak valid). Murah: satu query tambahan hanya pada kasus itu.
 */
class ResolverReferensi
{
    public const MAKS_PILIHAN = 5;

    public const MAKS_PANJANG = 100;

    public function bolehMembaca(User $user, JenisReferensi $jenis): bool
    {
        $modul = $jenis->modul;
        $model = $jenis->model;

        return $user->canAuthenticate()
            && $this->sppgId($user) !== null
            && Rbac::can($user, $modul, 'R')
            && ! Rbac::isSelfOnly($user, $modul, 'R')
            && Gate::forUser($user)->allows('viewAny', $model);
    }

    /**
     * Rujukan gabungan dari argumen tool. Bila NAMA disebut, resolusi SELALU memakai nama (ID dari LLM tidak dipercaya
     * dan tidak pernah memotong pemilihan ambigu): hasil nama tepat = dipakai (ID LLM yang berbeda diabaikan), ambigu
     * = slot pilihan, tidak ada = tidak ditemukan. ID hanya dipakai bila nama tidak disebut, dan tetap diverifikasi
     * milik SPPG pengguna (denganId).
     */
    /** @param  array{nama?: mixed, id?: mixed, teksPengguna?: ?string}  $rujukan */
    public function resolusi(User $user, JenisReferensi $jenis, array $rujukan): HasilResolusi
    {
        $rujukan += ['nama' => null, 'id' => null, 'teksPengguna' => null];
        ['nama' => $nama, 'id' => $id, 'teksPengguna' => $teksPengguna] = $rujukan;

        if (is_string($nama) && self::normalisasi($nama) !== '') {
            return $this->denganNama($user, $jenis, ['nama' => $nama, 'teksPengguna' => $teksPengguna]);
        }

        $id = self::idBulat($id);

        if ($id !== null && $id > 0) {
            return $this->resolusiId($user, $jenis, $id, $teksPengguna);
        }

        // Tanpa nama dan ID kosong/null/<= 0 (placeholder model) = rujukan tidak valid: ditanyakan ("sebutkan nama
        // bahannya"), BUKAN "tidak ditemukan" (yang menawari membuat data master baru).
        return new HasilResolusi(['status' => HasilResolusi::TIDAK_VALID]);
    }

    /** ID tanpa nama yang tidak tertulis di teks pengguna dianggap karangan LLM (tidak valid). */
    private function resolusiId(User $user, JenisReferensi $jenis, int $id, ?string $teksPengguna): HasilResolusi
    {
        $tertulis = $teksPengguna === null || trim($teksPengguna) === ''
            || preg_match('/(?<!\d)'.$id.'(?!\d)/', $teksPengguna) === 1;

        return $tertulis
            ? $this->denganId($user, $jenis, $id)
            : new HasilResolusi(['status' => HasilResolusi::TIDAK_VALID]);
    }

    /**
     * ID bilangan bulat dari argumen JSON: int apa adanya; float bulat (5.0, lolos skema "integer") menjadi int;
     * selain itu (pecahan, NaN/INF, di luar rentang, string, bool) = null.
     */
    public static function idBulat(mixed $id): ?int
    {
        if (is_int($id)) {
            return $id;
        }

        if (is_float($id) && is_finite($id) && floor($id) === $id && abs($id) <= 2 ** 53) {
            return (int) $id;
        }

        return null;
    }

    public function denganId(User $user, JenisReferensi $jenis, int $id): HasilResolusi
    {
        if (! $this->bolehMembaca($user, $jenis)) {
            return new HasilResolusi(['status' => HasilResolusi::DITOLAK, 'dicari' => '#'.$id]);
        }

        $query = $this->dasar($user, $jenis);
        $query->whereKey($id);
        $baris = $query->limit(1)->get();

        return $baris->isEmpty()
            ? new HasilResolusi(['status' => HasilResolusi::TIDAK_ADA, 'dicari' => '#'.$id])
            : new HasilResolusi(['status' => HasilResolusi::TEPAT, 'item' => $this->kandidat($jenis, $baris->first()), 'dicari' => '#'.$id]);
    }

    /**
     * Data master milik SPPG pengguna untuk sekumpulan ID (urutan masukan dipertahankan; yang tidak ada dilewati).
     *
     * @param  list<int>  $ids
     * @return array<int, KandidatReferensi>
     */
    public function banyakId(User $user, JenisReferensi $jenis, array $ids): array
    {
        $ids = array_values(array_unique(array_filter(array_map(self::idBulat(...), $ids), fn ($i) => $i !== null && $i > 0)));

        if ($ids === [] || ! $this->bolehMembaca($user, $jenis)) {
            return [];
        }

        $query = $this->dasar($user, $jenis);
        $query->whereKey($ids);
        $baris = $query->limit(100)->get();
        $baris = $baris->keyBy(fn (Model $m) => (int) $m->getKey());
        $hasil = [];

        foreach ($ids as $id) {
            if ($baris->has($id)) {
                $hasil[$id] = $this->kandidat($jenis, $baris->get($id));
            }
        }

        return $hasil;
    }

    /**
     * Resolusi satu nama ke data master SPPG pengguna.
     *
     * @param  array{nama: string, teksPengguna?: ?string}  $cari  nama yang disebut dan teks pesan
     *                                                             pengguna (penjagaan nama yang
     *                                                             dilengkapi LLM; null = tanpa penjagaan)
     */
    public function denganNama(User $user, JenisReferensi $jenis, array $cari): HasilResolusi
    {
        $cari += ['teksPengguna' => null];
        ['nama' => $nama, 'teksPengguna' => $teksPengguna] = $cari;
        $dicari = self::normalisasi($nama);

        if ($dicari === '') {
            return new HasilResolusi(['status' => HasilResolusi::TIDAK_VALID]);
        }

        if (! $this->bolehMembaca($user, $jenis)) {
            return new HasilResolusi(['status' => HasilResolusi::DITOLAK, 'dicari' => $dicari]);
        }

        return $this->cariTingkat($user, $jenis, ['dicari' => $dicari, 'teksPengguna' => $teksPengguna]);
    }

    /**
     * Tingkat cocok sama persis, awalan, lalu mengandung: tingkat pertama yang menghasilkan
     * data menentukan hasil (tepat, ambigu, atau tidak ada di semua tingkat).
     *
     * @param  array{dicari: string, teksPengguna: ?string}  $cari
     */
    private function cariTingkat(User $user, JenisReferensi $jenis, array $cari): HasilResolusi
    {
        ['dicari' => $dicari, 'teksPengguna' => $teksPengguna] = $cari;
        $kecil = mb_strtolower($dicari);
        $tingkat = $this->daftarTingkat($jenis, $kecil);
        $ambil = $this->pengambilTingkat($user, $jenis);

        foreach ($tingkat as $n => $filter) {
            $baris = $ambil($filter);

            // Nama sama persis tetapi tidak tertulis di pesan pengguna (dilengkapi LLM): bila juga awalan data lain,
            // jangan menebak -> pilihan dari tingkat awalan.
            if ($n === 0 && $baris->count() === 1 && ! self::tertulisDi($kecil, $teksPengguna)) {
                $awalan = $ambil($tingkat[1]);
                $baris = $awalan->count() > 1 ? $awalan : $baris;
            }

            $hasil = $this->hasilTingkat($jenis, $baris, $dicari);

            if ($hasil !== null) {
                return $hasil;
            }
        }

        return new HasilResolusi(['status' => HasilResolusi::TIDAK_ADA, 'dicari' => $dicari]);
    }

    /** @return list<callable(Builder<Model>): Builder<Model>> filter query per tingkat cocok */
    private function daftarTingkat(JenisReferensi $jenis, string $kecil): array
    {
        $kolom = $jenis->namaTerkutip();
        $escape = self::escapeLike($kecil);

        return [
            fn (Builder $q) => $q->whereRaw("LOWER({$kolom}) = ?", [$kecil]),
            fn (Builder $q) => $q->whereRaw("LOWER({$kolom}) LIKE ? ESCAPE '!'", [$escape.'%']),
            fn (Builder $q) => $q->whereRaw("LOWER({$kolom}) LIKE ? ESCAPE '!'", ['%'.$escape.'%']),
        ];
    }

    /** Pengambil baris satu tingkat: query dasar ber-scope, urut nama lalu kunci, maks pilihan + 1. */
    private function pengambilTingkat(User $user, JenisReferensi $jenis): callable
    {
        $kolomNama = $jenis->kolomNama;
        $modelClass = $jenis->model;
        $kunci = (new $modelClass)->getKeyName();

        return function (callable $filter) use ($user, $jenis, $kolomNama, $kunci) {
            $query = $filter($this->dasar($user, $jenis));
            $query->orderBy($kolomNama);
            $query->orderBy($kunci);

            return $query->limit(self::MAKS_PILIHAN + 1)->get();
        };
    }

    /** Hasil satu tingkat cocok: tepat (1 baris), ambigu (>1), atau null untuk lanjut tingkat berikut. */
    private function hasilTingkat(JenisReferensi $jenis, mixed $baris, string $dicari): ?HasilResolusi
    {
        if ($baris->count() === 1) {
            return new HasilResolusi(['status' => HasilResolusi::TEPAT, 'item' => $this->kandidat($jenis, $baris->first()), 'dicari' => $dicari]);
        }

        if ($baris->count() > 1) {
            $kandidat = [];

            foreach ($baris->take(self::MAKS_PILIHAN) as $model) {
                $kandidat[] = $this->kandidat($jenis, $model);
            }

            return new HasilResolusi([
                'status' => HasilResolusi::AMBIGU,
                'kandidat' => $kandidat,
                'lebihBanyak' => $baris->count() > self::MAKS_PILIHAN,
                'dicari' => $dicari,
            ]);
        }

        return null;
    }

    /** True bila nama (huruf kecil, ternormalisasi) tertulis di teks pengguna, atau teks tidak diketahui (tanpa penjagaan). */
    private static function tertulisDi(string $kecil, ?string $teksPengguna): bool
    {
        if ($teksPengguna === null || trim($teksPengguna) === '') {
            return true;
        }

        return str_contains(mb_strtolower(self::normalisasi($teksPengguna, false)), $kecil);
    }

    /**
     * Karakter format (bidi, zero-width) dibuang, kontrol/spasi beruntun menjadi satu spasi,
     * dipotong MAKS_PANJANG (tanpa potong untuk teks pesan pengguna pada penjagaan nama).
     */
    public static function normalisasi(string $nama, bool $batasi = true): string
    {
        $nama = (string) preg_replace('/\p{Cf}+/u', '', $nama);
        $nama = trim((string) preg_replace('/[\p{C}\s]+/u', ' ', $nama));

        return $batasi ? mb_substr($nama, 0, self::MAKS_PANJANG) : $nama;
    }

    /** Escape pola LIKE dengan karakter escape '!' (dipakai bersama ESCAPE '!'): ! % _ menjadi harfiah. */
    public static function escapeLike(string $teks): string
    {
        return str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $teks);
    }

    /** @return Builder<Model> */
    private function dasar(User $user, JenisReferensi $jenis): Builder
    {
        $modelClass = $jenis->model;
        /** @var Model $model */
        $model = new $modelClass;
        $kolom = [$model->getKeyName(), ...$jenis->kolomDasar()];

        // SppgScope (bila ActingUser) + batasan eksplisit SPPG aktif pengguna; SoftDeletes mengecualikan data terhapus.
        $query = $modelClass::query();
        $query->where($model->qualifyColumn($jenis->kolomSppg), $this->sppgId($user) ?? 0);
        $query->select(array_map(fn (string $k) => $model->qualifyColumn($k), $kolom));

        return $query;
    }

    private function kandidat(JenisReferensi $jenis, Model $m): KandidatReferensi
    {
        $kolomNama = $jenis->kolomNama;
        $kolomSatuan = $jenis->kolomSatuan;
        $atribut = $m->only(array_filter([$kolomNama, $kolomSatuan]));
        $satuan = $kolomSatuan === null ? null : ($atribut[$kolomSatuan] ?? null);

        return new KandidatReferensi((int) $m->getKey(), (string) ($atribut[$kolomNama] ?? ''), is_string($satuan) ? $satuan : null);
    }

    /**
     * SPPG pengguna = `users.sppg_id`, sumber yang SAMA dengan PilihanReferensiDraf::milik(), AiDraftExecutor, dan
     * StoreMenuRequest (exists bahan_bakus.sppg_id). Admin (lintas SPPG) dan Investor (baca saja, tanpa tool tulis)
     * tidak memakai resolusi nama (null = ditolak, fail closed).
     */
    private function sppgId(User $user): ?int
    {
        $role = $user->role;

        return $role === Role::Admin || $role === Role::Investor || $user->sppg_id === null ? null : (int) $user->sppg_id;
    }
}
