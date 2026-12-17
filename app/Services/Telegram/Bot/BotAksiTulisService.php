<?php

namespace App\Services\Telegram\Bot;

use App\Enums\Role;
use App\Enums\StatusKeluhan;
use App\Enums\StatusKirim;
use App\Http\Requests\Perjalanan\StoreNotifikasiPerjalananRequest;
use App\Models\AuditLog;
use App\Models\BotAksi;
use App\Models\FeedbackKeluhan;
use App\Models\JadwalDistribusi;
use App\Models\NotifikasiPerjalanan;
use App\Models\RekapHarian;
use App\Models\Scopes\SppgScope;
use App\Models\Sppg;
use App\Models\User;
use App\Services\Ai\ActingUser;
use App\Services\Keluhan\KeluhanService;
use App\Services\Perjalanan\OpsiBerangkat;
use App\Services\Perjalanan\TripNotificationService;
use App\Services\Rekap\DailySummaryService;
use App\Services\Telegram\Bot\Layar\FormatLayar;
use App\Services\Telegram\Bot\Layar\KonteksLayar;
use App\Services\Telegram\TelegramBotService;
use App\Support\Rbac;
use App\Support\SppgAktif;
use Carbon\Carbon;
use Carbon\CarbonInterface;
use Closure;
use Illuminate\Auth\Access\AuthorizationException;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;
use Throwable;

/**
 * Aksi tulis Bot berkonfirmasi dua langkah (R-02 PR-3, pola 3.7-B): tombol aksi `b1` pada layar baca -> layar
 * KONFIRMASI (rincian + "Ya, lakukan" / "Batal", satu grup token sekali pakai) -> service bisnis -> layar hasil.
 *
 * Aksi: kirim ulang rekap (DailySummaryService::kirimUlang), mulai perjalanan (TripNotificationService::pratinjau/mulai),
 * tindak lanjut keluhan baru -> diproses (KeluhanService::perbarui). Service yang sama dengan REST.
 *
 * Aturan (dicek ULANG di server pada setiap klik, pemanggil = BotCallbackHandler setelah pengguna dimuat ulang dan
 * SesiService::punyaSesiPenuh):
 * - Peran yang diizinkan per aksi (AKSI['peran']); admin dan investor tidak pernah. Huruf RBAC config/rbac.php saat ini.
 * - SPPG token == users.sppg_id saat ini == sppg_id subjek (IDOR lintas SPPG ditolak); Policy di dalam ActingUser + SppgAktif.
 * - Versi/keadaan yang DILIHAT pengguna disimpan di baris token (subjek_versi = sidik keadaan); berbeda -> BERUBAH ("data
 *   sudah berubah", muat ulang), dicek lagi di dalam transaksi dengan kunci baris tepat sebelum service.
 * - Rekap hanya hari ini/kemarin dan maks. 1x per rekap per `telegram.kirim_ulang_rekap_jeda_menit`; perjalanan hanya
 *   jadwal hari ini dan divalidasi dengan aturan StoreNotifikasiPerjalananRequest + TripNotificationService.
 * - Tidak ada teks keluhan, nama orang, kontak, atau chat id di layar/log/audit. Audit bersumber `bot` atas nama pengguna.
 */
class BotAksiTulisService
{
    use MenyusunLayarAksiTulis, MenyusunTombolAksiTulis;

    public const TIDAK_BERHAK = 'tidak_berhak';

    public const TIDAK_ADA = 'tidak_ada';

    public const BERUBAH = 'berubah';

    public const DI_LUAR_JENDELA = 'di_luar_jendela';

    /** Rekap masih berstatus "menunggu" (sedang/akan dikirim): kirim ulang lewat bot ditolak (temuan E2-2). */
    public const SEDANG_DIKIRIM = 'sedang_dikirim';

    public const PESAN_BERUBAH = 'Data sudah berubah sejak Anda melihatnya. Tidak ada perubahan yang dilakukan. Muat ulang untuk melihat data terbaru.';

    public const PESAN_SEDANG_DIKIRIM = 'Rekap ini sedang dikirim (status Menunggu). Tunggu sampai terkirim atau gagal sebelum mengirim ulang, atau gunakan Mini App.';

    public const PESAN_SUDAH_DIPROSES = 'Aksi sudah diproses. Periksa hasilnya di Mini App sebelum mencoba lagi.';

    /** Hasil jalankan() yang berarti efek bisnis SUDAH terjadi (tidak dapat ditarik). */
    public const HASIL_BEREFEK = ['dikirim_ulang', 'dimulai', 'diproses'];

    public const LABEL_YA = 'Ya, lakukan';

    public const LABEL_BATAL = 'Batal';

    /** Layar konfirmasi/hasil mulai perjalanan; layar baca daftar jadwal berangkat. */
    public const LAYAR_MULAI_PERJALANAN = 'mp';

    /**
     * Definisi aksi: jenis token aksi => [jenis token "Ya", subjek_tipe, peran yang boleh, modul RBAC, huruf, layar baca asal].
     *
     * @var array<string, array{ya: string, subjek: string, peran: list<Role>, modul: string, huruf: string, layar: string}>
     */
    public const AKSI = [
        BotAksi::JENIS_KIRIM_ULANG_REKAP => [
            'ya' => BotAksi::JENIS_YA_KIRIM_ULANG_REKAP, 'subjek' => BotAksi::SUBJEK_REKAP,
            'peran' => [Role::KepalaSppg], 'modul' => 'rekap-harian', 'huruf' => 'U', 'layar' => 'rk',
        ],
        BotAksi::JENIS_PICU_PERJALANAN => [
            'ya' => BotAksi::JENIS_YA_PICU_PERJALANAN, 'subjek' => BotAksi::SUBJEK_JADWAL_DISTRIBUSI,
            'peran' => [Role::KepalaSppg, Role::Relawan], 'modul' => 'notifikasi-perjalanan', 'huruf' => 'C', 'layar' => self::LAYAR_MULAI_PERJALANAN,
        ],
        BotAksi::JENIS_TINDAK_KELUHAN => [
            'ya' => BotAksi::JENIS_YA_TINDAK_KELUHAN, 'subjek' => BotAksi::SUBJEK_KELUHAN,
            'peran' => [Role::KepalaSppg, Role::AhliGizi], 'modul' => 'keluhan', 'huruf' => 'U', 'layar' => 'kl',
        ],
    ];

    /** Maks. tombol aksi per layar baca. */
    public const MAKS_TOMBOL = 5;

    public function __construct(
        private readonly BotAksiService $aksi,
        private readonly TelegramBotService $bot,
        private readonly DailySummaryService $harian,
        private readonly TripNotificationService $trip,
        private readonly KeluhanService $keluhan,
    ) {}

    // ------------------------------------------------------------------ identitas token

    /** Jenis token milik alur aksi tulis (aksi, "Ya", atau Batal). */
    public static function milik(?string $jenis): bool
    {
        return $jenis !== null && (isset(self::AKSI[$jenis]) || $jenis === BotAksi::JENIS_BATAL_AKSI || self::dariYa($jenis) !== null);
    }

    /** Kunci aksi (jenis token aksi) untuk token aksi/"Ya"/Batal; null bila jenis/subjek tidak cocok. */
    public static function aksiToken(BotAksi $token): ?string
    {
        $aksi = match (true) {
            isset(self::AKSI[$token->jenis]) => $token->jenis,
            $token->jenis === BotAksi::JENIS_BATAL_AKSI => self::dariSubjek($token->subjek_tipe),
            default => self::dariYa($token->jenis),
        };

        return $aksi !== null && $token->subjek_tipe === self::AKSI[$aksi]['subjek'] ? $aksi : null;
    }

    public static function tahapAksi(BotAksi $token): bool
    {
        return isset(self::AKSI[$token->jenis]);
    }

    private static function dariYa(string $jenis): ?string
    {
        foreach (self::AKSI as $kunci => $definisi) {
            if ($definisi['ya'] === $jenis) {
                return $kunci;
            }
        }

        return null;
    }

    private static function dariSubjek(?string $subjek): ?string
    {
        foreach (self::AKSI as $kunci => $definisi) {
            if ($definisi['subjek'] === $subjek) {
                return $kunci;
            }
        }

        return null;
    }

    // ------------------------------------------------------------------ hak

    /**
     * Hak tingkat peran SAAT INI untuk satu aksi (tanpa data): aktif, bukan admin/investor, peran diizinkan, punya SPPG
     * penempatan, dan huruf RBAC (termasuk unit relawan) dari config/rbac.php. Dipakai tombol beranda/layar dan tiap klik.
     */
    public function bolehAksi(User $user, string $aksi): bool
    {
        $definisi = self::AKSI[$aksi] ?? null;

        return $definisi !== null
            && $user->canAuthenticate()
            && ! $user->isAdmin()
            && $user->role instanceof Role
            && $user->role !== Role::Investor
            && in_array($user->role, $definisi['peran'], true)
            && $user->sppg_id !== null
            && Rbac::can($user, $definisi['modul'], $definisi['huruf'])
            && ! Rbac::isSelfOnly($user, $definisi['modul'], $definisi['huruf']);
    }

    /**
     * Hitung ulang hak + keadaan untuk token ini. null = boleh; selain itu TIDAK_BERHAK / TIDAK_ADA / BERUBAH /
     * DI_LUAR_JENDELA. Tidak mengubah data dan tidak menghabiskan token.
     */
    public function periksa(User $user, BotAksi $token): ?string
    {
        $aksi = self::aksiToken($token);

        if ($aksi === null || ! $this->bolehAksi($user, $aksi) || $token->sppg_id === null || $token->subjek_id === null
            || (int) $token->sppg_id !== (int) $user->sppg_id) {
            return self::TIDAK_BERHAK;
        }

        $sppgId = (int) $token->sppg_id;

        try {
            return $this->dalamKonteks($user, $sppgId, function () use ($user, $token, $aksi, $sppgId): ?string {
                $subjek = $this->muat($aksi, (int) $token->subjek_id);

                if ($subjek === null) {
                    return self::TIDAK_ADA;
                }

                if ((int) $subjek->getAttribute('sppg_id') !== $sppgId || ! $this->izinkan($user, $aksi, $subjek)) {
                    return self::TIDAK_BERHAK;
                }

                // Batal tidak mengubah data: cukup hak.
                if ($token->jenis === BotAksi::JENIS_BATAL_AKSI) {
                    return null;
                }

                if ($this->versi($aksi, $subjek) !== (int) $token->subjek_versi) {
                    return self::BERUBAH;
                }

                if (! $this->dalamJendela($aksi, $subjek)) {
                    return self::DI_LUAR_JENDELA;
                }

                return $this->sedangDikirim($aksi, $subjek) ? self::SEDANG_DIKIRIM : null;
            });
        } catch (AuthorizationException) {
            return self::TIDAK_BERHAK;
        }
    }

    // ------------------------------------------------------------------ tombol pada layar baca

    /**
     * Layar konfirmasi (dipanggil setelah periksa() lolos dan token aksi dikonsumsi). Rincian dari data segar server;
     * menerbitkan grup token "Ya, lakukan" + "Batal" dengan versi yang sama dengan yang dilihat pengguna.
     */
    public function konfirmasi(User $user, BotAksi $token, int $chatId): BotLayar
    {
        $aksi = (string) self::aksiToken($token);
        $sppgId = (int) $token->sppg_id;

        return $this->dalamKonteks($user, $sppgId, function () use ($user, $token, $chatId, $aksi, $sppgId): BotLayar {
            $subjek = $this->muat($aksi, (int) $token->subjek_id);

            if ($subjek === null) {
                return $this->layarPesan($user, $chatId, $aksi, $sppgId, 'Data tidak ditemukan atau sudah tidak berlaku.');
            }

            $nama = (string) (Sppg::query()->withoutGlobalScopes()->whereKey($sppgId)->value('nama') ?? 'SPPG');
            $rute = null;

            try {
                [$judul, $rincian, $rute] = match ($aksi) {
                    BotAksi::JENIS_KIRIM_ULANG_REKAP => $this->rincianRekap($subjek),
                    BotAksi::JENIS_PICU_PERJALANAN => $this->rincianPerjalanan($user, $subjek),
                    BotAksi::JENIS_TINDAK_KELUHAN => $this->rincianKeluhan($subjek),
                };
            } catch (ValidationException $e) {
                return $this->layarPesan($user, $chatId, $aksi, $sppgId, self::pesanValidasi($e));
            }

            $grup = BotAksiService::grupBaru();
            $opsi = ['sppg_id' => $sppgId, 'subjek_tipe' => $token->subjek_tipe, 'subjek_id' => (int) $token->subjek_id, 'subjek_versi' => (int) $token->subjek_versi];
            $aksiYa = $this->aksi->terbit($user, $chatId, self::AKSI[$aksi]['ya'], $opsi, $grup);
            $batal = $this->aksi->terbit($user, $chatId, BotAksi::JENIS_BATAL_AKSI, $opsi, $grup);
            $baris = [[$this->aksi->tombol(self::LABEL_YA, $aksiYa), $this->aksi->tombol(self::LABEL_BATAL, $batal)], ...($rute === null ? [] : $this->barisMiniApp($rute))];

            $teks = '<b>'.$this->e($judul).'</b>'."\nSPPG: ".$this->e($nama)."\n".implode("\n", array_map(fn (string $rincianItem) => $this->e($rincianItem), $rincian))
                ."\n\nTekan <b>".$this->e(self::LABEL_YA).'</b> untuk melanjutkan atau <b>Batal</b>. Tombol berlaku '
                .max(1, (int) config('telegram.callback_ttl_menit', 10)).' menit.';

            return (new BotLayar($teks, ['inline_keyboard' => $baris], true))->terlindungi();
        });
    }

    /**
     * Jalankan aksi (dipanggil setelah periksa() lolos dan token "Ya" dikonsumsi atomik). Di dalam transaksi: kunci baris
     * subjek, hitung ulang SPPG + Policy + versi + jendela, lalu SATU pemanggilan service. Penolakan aturan service
     * (mis. perjalanan ganda, mutu belum Layak) menjadi pesan ramah.
     *
     * @return array{hasil: string, layar: BotLayar}
     */
    public function jalankan(User $user, BotAksi $token, int $chatId): array
    {
        $aksi = (string) self::aksiToken($token);
        $sppgId = (int) $token->sppg_id;

        try {
            $hasil = AuditLog::withSource('bot', fn () => $this->dalamKonteks($user, $sppgId, fn () => DB::transaction(function () use ($user, $token, $aksi, $sppgId): array {
                $subjek = $this->muat($aksi, (int) $token->subjek_id, kunci: true);

                if ($subjek === null) {
                    return ['hasil' => 'tidak_ada'];
                }

                if ((int) $subjek->getAttribute('sppg_id') !== $sppgId || ! $this->izinkan($user, $aksi, $subjek)) {
                    return ['hasil' => 'ditolak_hak'];
                }

                if ($this->versi($aksi, $subjek) !== (int) $token->subjek_versi) {
                    return ['hasil' => 'konflik_versi'];
                }

                if (! $this->dalamJendela($aksi, $subjek)) {
                    return ['hasil' => 'di_luar_jendela'];
                }

                if ($this->sedangDikirim($aksi, $subjek)) {
                    return ['hasil' => self::SEDANG_DIKIRIM];
                }

                return match ($aksi) {
                    BotAksi::JENIS_KIRIM_ULANG_REKAP => $this->eksekusiRekap($user, $subjek),
                    BotAksi::JENIS_PICU_PERJALANAN => $this->eksekusiPerjalanan($user, $subjek),
                    BotAksi::JENIS_TINDAK_KELUHAN => $this->eksekusiKeluhan($user, $subjek),
                };
            })));
        } catch (ValidationException $e) {
            return ['hasil' => 'ditolak_aturan', 'layar' => $this->layarPesan($user, $chatId, $aksi, $sppgId, self::pesanValidasi($e))];
        } catch (AuthorizationException) {
            $hasil = ['hasil' => 'ditolak_hak'];
        } catch (Throwable $e) {
            BotGalat::catat($e, 'aksi_tulis');

            return ['hasil' => 'gagal', 'layar' => (new BotLayar('Terjadi kesalahan saat memproses aksi. Periksa hasilnya di Mini App sebelum mencoba lagi.', null, false))->terlindungi()];
        }

        // Hasil sudah final (transaksi selesai, efek mungkin sudah terjadi): galat saat menyusun layar hasil TIDAK boleh
        // dilaporkan sebagai "gagal" (temuan E2-4); pengguna diarahkan memeriksa Mini App, hasil dicatat sesuai efek.
        try {
            $layar = $this->layarHasil($user, $chatId, $aksi, $sppgId, $hasil);
        } catch (Throwable $e) {
            BotGalat::catat($e, 'aksi_tulis_layar');
            $layar = (new BotLayar(self::PESAN_SUDAH_DIPROSES, null, false))->terlindungi();
        }

        return ['hasil' => $hasil['hasil'], 'layar' => $layar];
    }

    /** @return array<string, mixed> */
    private function eksekusiRekap(User $user, RekapHarian $rekap): array
    {
        // Batas 1x per rekap per jeda (lintas pengguna): Cache::add atomik.
        $kunci = $this->kunciJedaRekap($rekap);

        if (! Cache::add($kunci, (int) $user->getKey(), max(1, (int) config('telegram.kirim_ulang_rekap_jeda_menit', 5)) * 60)) {
            return ['hasil' => 'dibatasi'];
        }

        $lama = $rekap->status_kirim?->value;

        try {
            $this->audit($user, 'bot_kirim_ulang_rekap', $rekap, ['status_kirim' => $lama], ['status_kirim' => 'menunggu']);
            $this->harian->kirimUlang($rekap);
        } catch (Throwable $e) {
            Cache::forget($kunci);

            throw $e;
        }

        return ['hasil' => 'dikirim_ulang', 'tanggal' => $rekap->tanggal->format('d/m/Y')];
    }

    /**
     * @return array<string, mixed>
     *
     * @throws ValidationException
     */
    private function eksekusiPerjalanan(User $user, JadwalDistribusi $jadwal): array
    {
        $this->validasiPerjalanan($user, $jadwal);
        // Audit ditulis SETELAH baris disimpan tetapi SEBELUM PerjalananDimulai dipancarkan (E2-3): bila audit gagal,
        // tidak ada event/notifikasi yang terjadwal (tidak bergantung pada afterCommit/dedup jalur notifikasi).
        $n = $this->trip->mulai($user, $jadwal, new OpsiBerangkat(setelahSimpan: fn (NotifikasiPerjalanan $baru) => $this->audit($user, 'bot_picu_perjalanan', $baru, [], [
            'jadwal_distribusi_id' => (int) $jadwal->id,
            'status_perjalanan' => $baru->status_perjalanan?->value,
            'dialihkan_ke_kepala' => (bool) $baru->dialihkan_ke_kepala,
        ])));

        return [
            'hasil' => 'dimulai',
            'tujuan' => FormatLayar::nama($jadwal->titikLayanan?->nama),
            'tiba' => Carbon::instance($n->estimasi_tiba)->setTimezone($this->trip->zona())->format('H:i'),
            'menit' => (int) $n->estimasi_menit,
            'pic' => ! $n->dialihkan_ke_kepala,
        ];
    }

    /** @return array<string, mixed> */
    private function eksekusiKeluhan(User $user, FeedbackKeluhan $k): array
    {
        $lama = $k->status?->value;
        $baru = $this->keluhan->perbarui($user, $k, ['status' => StatusKeluhan::Diproses->value]);
        $this->audit($user, 'bot_tindak_keluhan', $baru, ['status' => $lama], ['status' => $baru->status?->value]);

        return ['hasil' => 'diproses', 'id' => (int) $k->id];
    }

    // ------------------------------------------------------------------ layar hasil/pesan

    /**
     * @template T
     *
     * @param  Closure(): T  $pekerjaan
     * @return T
     */
    private function dalamKonteks(User $user, int $sppgId, Closure $pekerjaan): mixed
    {
        return ActingUser::run($user, fn () => app(SppgAktif::class)->untuk($user, $sppgId, $pekerjaan));
    }

    private function muat(string $aksi, int $id, bool $kunci = false): RekapHarian|JadwalDistribusi|FeedbackKeluhan|null
    {
        $kueri = match ($aksi) {
            BotAksi::JENIS_KIRIM_ULANG_REKAP => RekapHarian::query(),
            BotAksi::JENIS_PICU_PERJALANAN => JadwalDistribusi::query()->with(['titikLayanan', 'armada', 'jadwalProduksi']),
            BotAksi::JENIS_TINDAK_KELUHAN => FeedbackKeluhan::query()->with('titikLayanan'),
        };

        $kueri->withoutGlobalScope(SppgScope::class)->whereKey($id);

        if ($kunci) {
            $kueri->lockForUpdate();
        }

        /** @var RekapHarian|JadwalDistribusi|FeedbackKeluhan|null */
        return $kueri->first();
    }

    /** Policy di dalam konteks ActingUser + SPPG (pemanggil sudah masuk dalamKonteks). */
    private function izinkan(User $user, string $aksi, Model $subjek): bool
    {
        $gate = Gate::forUser($user);

        return match ($aksi) {
            BotAksi::JENIS_KIRIM_ULANG_REKAP, BotAksi::JENIS_TINDAK_KELUHAN => $gate->allows('update', $subjek),
            BotAksi::JENIS_PICU_PERJALANAN => $gate->allows('create', NotifikasiPerjalanan::class) && $gate->allows('view', $subjek),
            default => false,
        };
    }

    private function dalamJendela(string $aksi, Model $subjek): bool
    {
        return match ($aksi) {
            BotAksi::JENIS_KIRIM_ULANG_REKAP => in_array($subjek->tanggal?->format('Y-m-d'), $this->jendelaRekap(), true),
            BotAksi::JENIS_PICU_PERJALANAN => $subjek->tanggal_distribusi?->format('Y-m-d') === $this->hariIni()->toDateString(),
            default => true,
        };
    }

    /**
     * Sidik keadaan subjek yang DILIHAT pengguna (disimpan di bot_aksi.subjek_versi). Model tanpa kolom versi:
     * gabungan status + stempel waktu + keadaan yang ditampilkan di konfirmasi (penerima PIC, perjalanan aktif, mutu).
     */
    private function versi(string $aksi, Model $subjek): int
    {
        $stempel = fn (mixed $nilai): string => $nilai instanceof CarbonInterface ? (string) $nilai->getTimestamp() : (string) $nilai;

        $bagian = match ($aksi) {
            BotAksi::JENIS_KIRIM_ULANG_REKAP => [$subjek->status_kirim?->value, $stempel($subjek->dikirim_pada), $stempel($subjek->disusun_pada), $stempel($subjek->updated_at), $subjek->tanggal?->format('Y-m-d')],
            BotAksi::JENIS_PICU_PERJALANAN => [
                $subjek->status?->value, $subjek->tanggal_distribusi?->format('Y-m-d'), $subjek->titik_layanan_id, $subjek->armada_id, $stempel($subjek->updated_at),
                $subjek->titikLayanan?->picTerhubung(), $stempel($subjek->titikLayanan?->updated_at), $subjek->jadwalProduksi?->isLayakDistribusi(),
                // Semua perjalanan jadwal ini (status apa pun): mulai-lalu-batal di antara konfirmasi dan "Ya" mengubah sidik (E2-1).
                ...$this->sidikPerjalanan((int) $subjek->getKey()),
            ],
            BotAksi::JENIS_TINDAK_KELUHAN => [$subjek->status?->value, $subjek->prioritas?->value, $stempel($subjek->updated_at)],
            default => [],
        };

        return (int) sprintf('%u', crc32($aksi.'|'.json_encode($bagian)));
    }

    /** @return list<int|string|null> jumlah, id terbesar, dan updated_at terbaru semua perjalanan jadwal */
    private function sidikPerjalanan(int $jadwalId): array
    {
        $kueri = NotifikasiPerjalanan::query()->withoutGlobalScope(SppgScope::class)->where('jadwal_distribusi_id', $jadwalId);
        $aktif = (clone $kueri)->aktif()->count();
        $baris = $kueri->toBase()->selectRaw('count(*) as n, max(id) as m, max(updated_at) as u')->first();

        return [$aktif, (int) ($baris->n ?? 0), (int) ($baris->m ?? 0), (string) ($baris->u ?? '')];
    }

    /** Rekap masih "menunggu" (sedang/akan dikirim) -> kirim ulang lewat bot ditolak; REST tidak terpengaruh. */
    private function sedangDikirim(string $aksi, Model $subjek): bool
    {
        return $aksi === BotAksi::JENIS_KIRIM_ULANG_REKAP && $subjek->status_kirim === StatusKirim::Menunggu;
    }

    /**
     * Validasi setara POST /notifikasi-perjalanan: aturan StoreNotifikasiPerjalananRequest (jadwal milik SPPG pengguna,
     * belum dihapus; tanpa waktu/estimasi manual) + aturan keberangkatan service (status siap, mutu Layak, tanpa perjalanan aktif).
     *
     * @throws ValidationException
     */
    private function validasiPerjalanan(User $user, JadwalDistribusi $jadwal): void
    {
        $request = StoreNotifikasiPerjalananRequest::create('/', 'POST');
        $request->setUserResolver(fn () => $user);
        Validator::make(['jadwal_distribusi_id' => (int) $jadwal->id], $request->rules(), $request->messages())->validate();
        $this->trip->pastikanBisaBerangkat($jadwal);
    }

    /**
     * Tombol aksi `b1` dengan versi keadaan saat ini (dipakai ulang selama subjek/versi sama, agar Segarkan tidak menumpuk token).
     *
     * @return array{text: string, callback_data: string}
     */
    private function tombolAksi(User $user, KonteksLayar $konteks, string $aksi, int $sppgId, Model $subjek, string $label): array
    {
        $token = $this->aksi->terbitAtauPakai($user, $konteks->chatId, $aksi, [
            'sppg_id' => $sppgId,
            'subjek_tipe' => self::AKSI[$aksi]['subjek'],
            'subjek_id' => (int) $subjek->getKey(),
            'subjek_versi' => $this->versi($aksi, $subjek),
        ]);

        return $this->aksi->tombol($label, $token);
    }

    /** @return array{0: string, 1: string} [hari ini, kemarin] (Y-m-d, zona operasional) */
    private function jendelaRekap(): array
    {
        $hari = $this->hariIni();

        return [$hari->toDateString(), $hari->copy()->subDay()->toDateString()];
    }

    private function hariIni(): Carbon
    {
        return Carbon::now((string) config('operasional.timezone', 'Asia/Jakarta'))->startOfDay();
    }

    private function kunciJedaRekap(RekapHarian $rekap): string
    {
        return 'bot:kirim-ulang-rekap:'.(int) $rekap->getKey();
    }

    /**
     * Jejak audit aksi bot atas nama pengguna (sumber `bot`). Nilai dibangun server (status/id saja): tanpa teks keluhan,
     * pesan perjalanan, chat id PIC, nama, atau kontak. Model ini tidak memakai trait Auditable, jadi baris ditulis eksplisit.
     *
     * @param  array<string, mixed>  $lama
     * @param  array<string, mixed>  $baru
     */
    private function audit(User $user, string $event, Model $subjek, array $lama, array $baru): void
    {
        $log = new AuditLog;
        $log->forceFill([
            'sppg_id' => (int) $subjek->getAttribute('sppg_id'),
            'user_id' => (int) $user->getKey(),
            'event' => $event,
            'auditable_type' => $subjek->getMorphClass(),
            'auditable_id' => (int) $subjek->getKey(),
            'old_values' => $lama === [] ? null : $lama,
            'new_values' => $baru === [] ? null : $baru,
            'ip' => null,
            'user_agent' => null,
            'sumber' => 'bot',
        ])->save();
    }

    /** Waktu WIB 'd/m H:i' (teks biasa). */
    private static function waktu(?CarbonInterface $waktuNilai): string
    {
        return $waktuNilai === null ? '-' : Carbon::instance($waktuNilai)->setTimezone(FormatLayar::zona())->format('d/m H:i');
    }

    /** Pesan validasi pertama (teks tetap dari server, bukan input pengguna). */
    private static function pesanValidasi(ValidationException $e): string
    {
        $pesan = collect($e->errors())->flatten()->first();

        return is_string($pesan) && $pesan !== '' ? $pesan : 'Aksi tidak dapat diproses oleh aturan sistem.';
    }

    private function e(mixed $nilai): string
    {
        return TelegramBotService::escapeHtml((string) $nilai);
    }
}
