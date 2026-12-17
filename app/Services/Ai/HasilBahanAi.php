<?php

namespace App\Services\Ai;

use App\Services\Ai\Llm\ToolCall;
use App\Services\Ai\Tools\ToolResult;
use App\Services\Ai\Tools\WriteDraftTool;

/** Hasil pencarian yang sudah dibatasi Policy dan SPPG untuk satu giliran percakapan. */
final class HasilBahanAi
{
    /** @var array<int, array<string, mixed>>|null Null bila pencarian belum dijalankan. */
    private ?array $hasil = null;

    private bool $adaLagi = false;

    private bool $adaHasilLain = false;

    private readonly bool $tanyaStok;

    public function __construct(private readonly string $text)
    {
        $this->tanyaStok = preg_match('~\bstok(?:nya)?\b~iu', $text) === 1;
    }

    public function catat(ToolCall $call, ToolResult $result): void
    {
        if ($result->status !== ToolResult::OK) {
            return;
        }

        if ($call->name !== 'cari_bahan_baku' || (! $this->tanyaStok && isset($call->arguments['id']))) {
            $this->adaHasilLain = true;

            return;
        }

        $this->hasil ??= [];
        foreach ($result->data['hasil'] as $baris) {
            $this->hasil[$baris['id']] = $baris;
        }
        $this->adaLagi = $this->adaLagi || $result->data['ada_lagi'];
    }

    public function sudahDicari(): bool
    {
        return $this->hasil !== null;
    }

    public function lengkapi(string $reply): ?string
    {
        $ringkasan = $this->ringkas($reply);
        if ($ringkasan === null) {
            return null;
        }

        return $this->adaHasilLain && $reply !== '' ? $ringkasan."\n\n".$reply : $ringkasan;
    }

    private function ringkas(string $reply): ?string
    {
        $text = $this->text;
        $totalStok = $this->tanyaStok && preg_match('~\b(?:total|gabungan|keseluruhan)\b~iu', $text) === 1;
        $stokMinimum = $this->tanyaStok && preg_match('~\b(?:minimum|minimal)\b~iu', $text) === 1;
        $stokAktual = $this->tanyaStok && preg_match('~\b(?:aktual|saat ini|sekarang|tersisa|stok(?:nya)?\s+(?:dan|serta)\s+(?:stok\s+)?(?:minimum|minimal))\b~iu', $text) === 1;

        return match (true) {
            $this->hasil === null => null,
            $stokMinimum && $stokAktual && $this->hasil !== [] => $this->ringkasanStokBahan($reply, $totalStok, 'stok aktual')."\n\n"
                .$this->ringkasanStokBahan($reply, $totalStok, 'stok minimum'),
            $this->tanyaStok => $this->ringkasanStokBahan($reply, $totalStok, $stokMinimum ? 'stok minimum' : 'stok'),
            preg_match('~\b(?:daftar|cari(?:kan)?|tampilkan|sebutkan|apa\s+saja)\b~iu', $text) === 1 => $this->daftarBahanBaku($this->hasil, $reply, $this->adaLagi),
            default => null,
        };
    }

    /** @param array<int, array<string, mixed>> $hasil Baris dari tool baca yang sudah dibatasi Policy dan SPPG. */
    private function daftarBahanBaku(array $hasil, string $reply, bool $adaLagi): ?string
    {
        if ($hasil === []) {
            return 'Tidak ada bahan baku yang cocok dengan pencarian.';
        }

        $baris = [];
        $namaAman = [];
        foreach ($hasil as $bahan) {
            $nama = $this->teksBahanAman($bahan['nama']);
            if ($nama === '') {
                $baris[] = '- [Nama tidak dapat ditampilkan]';

                continue;
            }

            $baris[] = '- '.$nama;
            $namaAman[] = $nama;
        }

        // Cocokkan nama terpanjang lebih dulu agar "Beras Merah" tidak dihitung juga sebagai "Beras".
        usort($namaAman, fn (string $a, string $b) => strlen($b) <=> strlen($a));
        $jumlahCocok = 0;
        foreach ($namaAman as $nama) {
            $pola = '~(?<![\p{L}\p{N}])'.preg_quote($nama, '~').'(?![\p{L}\p{N}])~iu';
            $reply = (string) preg_replace($pola, "\n", $reply, 1, $cocok);
            $jumlahCocok += $cocok;
        }

        if ($jumlahCocok === count($hasil)) {
            return null;
        }

        if ($adaLagi) {
            $baris[] = 'Masih ada hasil lain. Persempit pencarian untuk melihatnya.';
        }

        return "Bahan baku yang ditemukan:\n".implode("\n", $baris);
    }

    private function ringkasanStokBahan(string $reply, bool $total, string $label): ?string
    {
        if ($this->hasil === []) {
            return 'Tidak ada bahan baku yang cocok untuk diperiksa '.$label.'nya.';
        }

        $perSatuan = [];
        $baris = [];
        foreach ($this->hasil as $bahan) {
            $satuan = $this->teksBahanAman($bahan['satuan'] ?? '');
            $stok = (string) ($bahan[$label === 'stok minimum' ? 'stok_minimum' : 'stok'] ?? '');
            if ($satuan === '' || preg_match('~^\d+(?:\.\d{1,3})?$~D', $stok) !== 1) {
                continue;
            }

            $kunciSatuan = mb_strtolower($satuan);
            $perSatuan[$kunciSatuan] = bcadd($perSatuan[$kunciSatuan] ?? '0', $stok, 3);
            $nama = $this->teksBahanAman($bahan['nama']) ?: '[Nama tidak dapat ditampilkan]';
            $baris[] = '- '.$nama.': '.$this->jumlahStok($stok, $satuan);
        }

        if ($baris === []) {
            return 'Jumlah dan satuan '.$label.' belum tersedia untuk hasil pencarian ini.';
        }

        $sebagian = $this->adaLagi || count($baris) !== count($this->hasil);
        if ($label === 'stok' && ($total || count($this->hasil) === 1) && count($perSatuan) === 1 && ! $sebagian
            && $this->jawabanStokSesuai(reset($perSatuan), (string) array_key_first($perSatuan), $reply)) {
            return null;
        }

        if ($total) {
            ksort($perSatuan, SORT_STRING);
            $jumlah = [];
            foreach ($perSatuan as $satuan => $stok) {
                $jumlah[] = $this->jumlahStok($stok, (string) $satuan);
            }

            return 'Total '.$label.($sebagian ? ' dari data yang tersedia: ' : ': ').implode(', ', $jumlah).'.';
        }

        return ucfirst($label).($sebagian ? " dari data yang tersedia:\n" : " bahan baku:\n").implode("\n", $baris);
    }

    private function jawabanStokSesuai(string $stok, string $satuan, string $reply): bool
    {
        $pola = '~\b(?:stok(?:nya)?|total(?:nya)?)[\s:]*(?:(?:stok|saat ini|tersisa|tinggal|ada|adalah|sebesar)\s+)*'
            .'([0-9]{1,3}(?:[ \x{00A0}\x{202F}][0-9]{3})+|[0-9]+)([.,][0-9]{1,3})?\s*'.preg_quote($satuan, '~').'(?![\p{L}\p{N}])~iu';

        if (preg_match($pola, $reply, $cocok) !== 1) {
            return false;
        }

        $bulat = (string) preg_replace('~[ \x{00A0}\x{202F}]~u', '', $cocok[1]);
        $desimal = str_replace(',', '.', $cocok[2] ?? '');

        return bccomp($bulat.$desimal, $stok, 3) === 0;
    }

    private function jumlahStok(string $stok, string $satuan): string
    {
        [$bulat, $desimal] = array_pad(explode('.', $stok, 2), 2, '');
        $bulat = (string) preg_replace('~\B(?=(?:[0-9]{3})+$)~', "\u{202F}", $bulat);
        $desimal = rtrim($desimal, '0');

        return $bulat.($desimal === '' ? '' : ','.$desimal).' '.$satuan;
    }

    private function teksBahanAman(string $teks): string
    {
        [$bersih] = PenyaringBalasan::saring($teks);
        $teks = $bersih === null ? '' : WriteDraftTool::satuBaris(AiAgentService::tanpaMarkdown($bersih));

        return PenyaringBalasan::adaJejakInternal($teks) ? '' : $teks;
    }
}
