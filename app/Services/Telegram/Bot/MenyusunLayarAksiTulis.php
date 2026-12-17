<?php

namespace App\Services\Telegram\Bot;

use App\Models\BotAksi;
use App\Models\FeedbackKeluhan;
use App\Models\JadwalDistribusi;
use App\Models\RekapHarian;
use App\Models\User;
use App\Services\Telegram\Bot\Layar\FormatLayar;
use App\Services\Telegram\Bot\Layar\KonteksLayar;
use App\Services\Telegram\TelegramBotService;
use Carbon\Carbon;
use Illuminate\Support\Facades\Cache;
use Illuminate\Validation\ValidationException;

/**
 * Rincian konfirmasi dan layar hasil/batal aksi tulis bot.
 *
 * Diekstrak verbatim dari BotAksiTulisService (Extract Class via trait) untuk memecah kelas besar;
 * trait ini hanya dipakai BotAksiTulisService dan urutan/logika di dalamnya tidak diubah.
 */
trait MenyusunLayarAksiTulis
{
    /**
     * @return array{0: string, 1: list<string>, 2: ?string}
     */
    private function rincianRekap(RekapHarian $rekap): array
    {
        if (Cache::has($this->kunciJedaRekap($rekap))) {
            throw ValidationException::withMessages(['rekap' => [$this->pesanJedaRekap()]]);
        }

        $status = $rekap->status_kirim?->label() ?? '-';
        $dikirim = $rekap->dikirim_pada === null ? '' : ' (dikirim '.self::waktu($rekap->dikirim_pada).')';

        return ['Konfirmasi: kirim ulang rekap', [
            'Rekap tanggal: '.$rekap->tanggal->format('d/m/Y'),
            'Status kirim saat ini: '.$status.$dikirim,
            'Rekap akan dikirim ulang ke penerima rekap (Kepala SPPG, Ahli Gizi, Akuntan) lewat Telegram.',
            'Pengiriman tidak dapat ditarik kembali.',
        ], null];
    }

    /**
     * @return array{0: string, 1: list<string>, 2: ?string}
     *
     * @throws ValidationException
     */
    private function rincianPerjalanan(User $user, JadwalDistribusi $jadwal): array
    {
        $this->validasiPerjalanan($user, $jadwal);
        $p = $this->trip->pratinjau($jadwal);
        $zona = $this->trip->zona();

        return ['Konfirmasi: mulai perjalanan', [
            'Tujuan: '.FormatLayar::nama($jadwal->titikLayanan?->nama),
            'Kendaraan: '.($jadwal->armada?->plat_nomor === null ? 'Mobil SPPG' : FormatLayar::nama($jadwal->armada->plat_nomor)),
            'Berangkat: sekarang ('.Carbon::instance($p['waktu_berangkat'])->setTimezone($zona)->format('H:i').' WIB)',
            sprintf('Estimasi tiba: %s WIB (%d menit, dihitung ulang saat berangkat)', Carbon::instance($p['estimasi_tiba'])->setTimezone($zona)->format('H:i'), $p['estimasi_menit']),
            'Notifikasi dikirim ke: '.($p['penerima'] === 'pic' ? 'PIC titik layanan (Telegram)' : 'Kepala SPPG (PIC titik layanan belum terhubung)'),
            'Notifikasi tidak dapat ditarik kembali.',
        ], null];
    }

    /**
     * Rincian keluhan TANPA teks keluhan/tindak lanjut (bisa memuat data pribadi): kategori, prioritas, titik, tanggal.
     *
     * @return array{0: string, 1: list<string>, 2: ?string}
     */
    private function rincianKeluhan(FeedbackKeluhan $k): array
    {
        return ['Konfirmasi: tindak lanjut keluhan', [
            sprintf('Keluhan #%d: %s, prioritas %s', $k->id, $k->kategori?->label() ?? '-', strtoupper((string) $k->prioritas?->value)),
            'Titik layanan: '.FormatLayar::nama($k->titikLayanan?->nama),
            'Dicatat: '.self::waktu($k->created_at),
            'Status: Baru -> Diproses',
            'Isi keluhan tidak ditampilkan di chat. Penyelesaian (selesai/ditolak) beserta catatan tindak lanjut dilakukan di Mini App.',
        ], '/keluhan/'.$k->id];
    }

    // ------------------------------------------------------------------ langkah 2: jalankan

    /** Layar setelah Batal: tanpa perubahan data. */
    public function layarBatal(User $user, BotAksi $token, int $chatId): BotLayar
    {
        $aksi = self::aksiToken($token);

        return (new BotLayar('Dibatalkan. Tidak ada perubahan data.', ['inline_keyboard' => $this->kaki($user, $chatId, $aksi, (int) $token->sppg_id, 'Kembali')], true))->terlindungi();
    }

    /** Layar "data sudah berubah" / "di luar jendela" untuk token basi (dari periksa()). */
    public function layarTolakKeadaan(User $user, BotAksi $token, int $chatId, string $alasan): BotLayar
    {
        $aksi = (string) self::aksiToken($token);

        return $this->layarPesan($user, $chatId, $aksi, (int) $token->sppg_id, match ($alasan) {
            self::BERUBAH => self::PESAN_BERUBAH,
            self::SEDANG_DIKIRIM => self::PESAN_SEDANG_DIKIRIM,
            default => $this->pesanJendela($aksi),
        });
    }

    /** @param array<string, mixed> $h */
    private function layarHasil(User $user, int $chatId, string $aksi, int $sppgId, array $h): BotLayar
    {
        $e = $this->e(...);

        return match ($h['hasil']) {
            'dikirim_ulang' => (new BotLayar(
                "<b>Rekap dikirim ulang</b>\nRekap tanggal ".$e($h['tanggal']).' sedang dikirim ulang ke penerima rekap. Status kirim: Menunggu.',
                ['inline_keyboard' => $this->kaki($user, $chatId, $aksi, $sppgId, 'Kembali ke Rekap')], true))->terlindungi(),
            'dimulai' => (new BotLayar(
                "<b>Perjalanan dimulai</b>\nTujuan: ".$e($h['tujuan'])."\nEstimasi tiba: ".$e($h['tiba']).' WIB ('.(int) $h['menit']." menit)\nNotifikasi: "
                .($h['pic'] ? 'dikirim ke PIC titik layanan.' : 'PIC titik layanan belum terhubung, dialihkan ke Kepala SPPG.'),
                ['inline_keyboard' => $this->kaki($user, $chatId, $aksi, $sppgId, 'Kembali')], true))->terlindungi(),
            'diproses' => (new BotLayar(
                '<b>Keluhan #'.(int) $h['id']." kini Diproses</b>\nPenyelesaian (selesai/ditolak) beserta catatan tindak lanjut dilakukan di Mini App.",
                ['inline_keyboard' => [...$this->barisMiniApp('/keluhan/'.(int) $h['id']), ...$this->kaki($user, $chatId, $aksi, $sppgId, 'Kembali ke Keluhan')]], true))->terlindungi(),
            'konflik_versi' => $this->layarPesan($user, $chatId, $aksi, $sppgId, self::PESAN_BERUBAH),
            'di_luar_jendela' => $this->layarPesan($user, $chatId, $aksi, $sppgId, $this->pesanJendela($aksi)),
            'dibatasi' => $this->layarPesan($user, $chatId, $aksi, $sppgId, $this->pesanJedaRekap()),
            self::SEDANG_DIKIRIM => $this->layarPesan($user, $chatId, $aksi, $sppgId, self::PESAN_SEDANG_DIKIRIM),
            'tidak_ada' => $this->layarPesan($user, $chatId, $aksi, $sppgId, 'Data tidak ditemukan atau sudah tidak berlaku. Tidak ada perubahan yang dilakukan.'),
            default => (new BotLayar('Anda tidak berhak melakukan aksi ini. Tidak ada perubahan yang dilakukan.', null, false))->terlindungi(),
        };
    }

    /** Pesan ramah + tombol "Muat ulang" (navigasi `n1` ke layar baca asal; hak dicek ulang saat diklik) + Beranda. */
    private function layarPesan(User $user, int $chatId, ?string $aksi, int $sppgId, string $pesan): BotLayar
    {
        return (new BotLayar($this->e($pesan), ['inline_keyboard' => $this->kaki($user, $chatId, $aksi, $sppgId, 'Muat ulang')], true))->terlindungi();
    }

    /** @return list<list<array<string, mixed>>> */
    private function kaki(User $user, int $chatId, ?string $aksi, int $sppgId, string $labelKembali): array
    {
        $konteks = new KonteksLayar($chatId, (int) $user->telegram_id);
        $baris = [];

        if ($aksi !== null) {
            $baris[] = $konteks->tombol($labelKembali, self::AKSI[$aksi]['layar'], $sppgId);
        }

        $baris[] = $konteks->tombol('Beranda', BotLayarRegistry::BERANDA, $sppgId);

        return [$baris];
    }

    private function pesanJendela(string $aksi): string
    {
        return match ($aksi) {
            BotAksi::JENIS_KIRIM_ULANG_REKAP => 'Kirim ulang lewat bot hanya untuk rekap hari ini dan kemarin. Gunakan Mini App untuk rekap lain.',
            BotAksi::JENIS_PICU_PERJALANAN => 'Perjalanan lewat bot hanya dapat dimulai untuk jadwal distribusi hari ini.',
            default => self::PESAN_BERUBAH,
        };
    }

    private function pesanJedaRekap(): string
    {
        return 'Rekap ini baru saja dikirim ulang. Coba lagi setelah '.max(1, (int) config('telegram.kirim_ulang_rekap_jeda_menit', 5)).' menit.';
    }

    // ------------------------------------------------------------------ util

    /** @return list<list<array<string, mixed>>> baris tombol web_app "Buka di Mini App" (kosong bila URL Mini App bukan HTTPS) */
    private function barisMiniApp(string $rute): array
    {
        $tombol = TelegramBotService::webAppButton('Buka di Mini App', $this->bot->miniAppUrl(['r' => $rute], $rute));

        return $tombol === null ? [] : [[$tombol]];
    }
}
