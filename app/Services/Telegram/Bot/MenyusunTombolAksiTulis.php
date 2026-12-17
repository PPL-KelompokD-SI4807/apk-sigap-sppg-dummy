<?php

namespace App\Services\Telegram\Bot;

use App\Enums\StatusJadwalDistribusi;
use App\Enums\StatusKeluhan;
use App\Models\BotAksi;
use App\Models\FeedbackKeluhan;
use App\Models\JadwalDistribusi;
use App\Models\RekapHarian;
use App\Models\Scopes\SppgScope;
use App\Models\User;
use App\Services\Telegram\Bot\Layar\FormatLayar;
use App\Services\Telegram\Bot\Layar\KonteksLayar;
use Illuminate\Validation\ValidationException;

/**
 * Penyusunan tombol aksi tulis (rekap, keluhan, daftar berangkat) pada layar bot.
 *
 * Diekstrak verbatim dari BotAksiTulisService (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai BotAksiTulisService dan urutan/logika di dalamnya tidak diubah.
 */
trait MenyusunTombolAksiTulis
{
    /**
     * Tombol "Kirim ulang rekap" (hari ini dan kemarin yang sudah tersimpan) untuk layar Rekap. Dipanggil di dalam
     * konteks render BotNavigasi (ActingUser + SPPG). Admin/investor/peran tanpa hak: tidak ada tombol, tidak ada token.
     *
     * @return list<list<array<string, mixed>>>
     */
    public function tombolRekap(User $user, int $sppgId, KonteksLayar $konteks): array
    {
        $aksi = BotAksi::JENIS_KIRIM_ULANG_REKAP;

        if (! $this->bolehAksi($user, $aksi) || (int) $user->sppg_id !== $sppgId) {
            return [];
        }

        return $this->dalamKonteks($user, $sppgId, function () use ($user, $sppgId, $konteks, $aksi): array {
            [$hari, $kemarin] = $this->jendelaRekap();
            $baris = [];

            $rekap = RekapHarian::query()->withoutGlobalScope(SppgScope::class)
                ->where('sppg_id', $sppgId)
                ->where(fn ($q) => $q->whereDate('tanggal', $hari)->orWhereDate('tanggal', $kemarin))
                ->orderByDesc('tanggal')->limit(2)->get();

            foreach ($rekap as $r) {
                // Rekap berstatus "menunggu" sedang/akan dikirim: tanpa tombol (E2-2).
                if (! $this->sedangDikirim($aksi, $r) && $this->izinkan($user, $aksi, $r)) {
                    $baris[] = [$this->tombolAksi($user, $konteks, $aksi, $sppgId, $r, 'Kirim ulang rekap '.$r->tanggal->format('d/m'))];
                }
            }

            return $baris;
        });
    }

    /**
     * Tombol "Proses keluhan #id" untuk keluhan BERSTATUS BARU di antara baris yang sedang ditampilkan layar Keluhan
     * (id dari tool baca katalog, divalidasi ulang di sini). Label tanpa teks keluhan.
     *
     * @param  list<array<string, mixed>>  $barisTampil
     * @return list<list<array<string, mixed>>>
     */
    public function tombolKeluhan(User $user, int $sppgId, KonteksLayar $konteks, array $barisTampil): array
    {
        $aksi = BotAksi::JENIS_TINDAK_KELUHAN;
        $ids = array_values(array_unique(array_filter(array_map(fn (array $b) => is_numeric($b['id'] ?? null) ? (int) $b['id'] : null, $barisTampil))));

        if ($ids === [] || ! $this->bolehAksi($user, $aksi) || (int) $user->sppg_id !== $sppgId) {
            return [];
        }

        return $this->dalamKonteks($user, $sppgId, function () use ($user, $sppgId, $konteks, $aksi, $ids): array {
            $keluhan = FeedbackKeluhan::query()->withoutGlobalScope(SppgScope::class)
                ->where('sppg_id', $sppgId)->whereIn('id', $ids)->where('status', StatusKeluhan::Baru->value)
                ->get()->keyBy('id');
            $tombol = [];

            foreach ($ids as $id) {
                $k = $keluhan->get($id);

                if ($k !== null && count($tombol) < self::MAKS_TOMBOL && $this->izinkan($user, $aksi, $k)) {
                    $tombol[] = $this->tombolAksi($user, $konteks, $aksi, $sppgId, $k, 'Proses keluhan #'.$id);
                }
            }

            return BotTombol::susun($tombol);
        });
    }

    /**
     * Isi layar "Mulai Perjalanan": jadwal distribusi HARI INI berstatus siap/berangkat milik SPPG. Jadwal yang lolos
     * aturan keberangkatan mendapat tombol; yang tidak (mis. mutu belum Layak, sudah ada perjalanan aktif) ditampilkan
     * dengan alasan ramah tanpa tombol.
     *
     * @return array{isi: list<string>, tombol: list<list<array<string, mixed>>>}
     */
    public function daftarBerangkat(User $user, int $sppgId, KonteksLayar $konteks): array
    {
        $aksi = BotAksi::JENIS_PICU_PERJALANAN;

        if (! $this->bolehAksi($user, $aksi) || (int) $user->sppg_id !== $sppgId) {
            return ['isi' => ['Anda tidak dapat memulai perjalanan.'], 'tombol' => []];
        }

        return $this->dalamKonteks($user, $sppgId, function () use ($user, $sppgId, $konteks, $aksi): array {
            $jadwal = JadwalDistribusi::query()->withoutGlobalScope(SppgScope::class)
                ->with(['titikLayanan', 'armada', 'jadwalProduksi'])
                ->where('sppg_id', $sppgId)
                ->whereDate('tanggal_distribusi', $this->hariIni()->toDateString())
                ->whereIn('status', [StatusJadwalDistribusi::Siap->value, StatusJadwalDistribusi::Berangkat->value])
                ->orderBy('jam_berangkat')->orderBy('id')->limit(8)->get();

            $isi = [];
            $baris = [];

            foreach ($jadwal as $j) {
                if (! $this->izinkan($user, $aksi, $j)) {
                    continue;
                }

                $tujuan = FormatLayar::nama($j->titikLayanan?->nama);
                $jam = FormatLayar::jam($j->jam_berangkat);

                try {
                    $this->validasiPerjalanan($user, $j);
                    $isi[] = '- '.$this->e(sprintf('%s %s, %s porsi: siap berangkat', $jam, $tujuan, FormatLayar::angka($j->jumlah_porsi)));

                    if (count($baris) < self::MAKS_TOMBOL) {
                        $baris[] = [$this->tombolAksi($user, $konteks, $aksi, $sppgId, $j, mb_substr('Berangkat: '.$tujuan, 0, 40).' ('.$jam.')')];
                    }
                } catch (ValidationException $e) {
                    $isi[] = '- '.$this->e(sprintf('%s %s: %s', $jam, $tujuan, self::pesanValidasi($e)));
                }
            }

            if ($isi === []) {
                $isi[] = 'Tidak ada jadwal distribusi hari ini yang siap berangkat.';
            }

            return ['isi' => $isi, 'tombol' => $baris];
        });
    }

    // ------------------------------------------------------------------ langkah 1: layar konfirmasi
}
