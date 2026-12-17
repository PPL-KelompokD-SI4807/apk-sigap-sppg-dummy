<?php

namespace App\Services\Ai\Eksekusi;

/**
 * Cara sebuah draf dijalankan lewat tombol konfirmasi Bot: rute REST modul yang SUDAH ada (dipanggil sebagai
 * sub-request internal atas nama pengguna penekan tombol, lihat PermintaanInternal), bukan logika tulis tersendiri.
 *
 * - $rute: nama rute Laravel (mis. 'api.v1.pemasok.store'); null = tidak dapat dijalankan dari chat.
 * - $parameterRute: nama parameter rute untuk id target (ubah/hapus), mis. 'pemasok', 'user'.
 * - $kirimAiDraftId: endpoint menerima `ai_draft_id` (AiDraftConfirmer menandai draf di transaksi yang sama).
 * - $butuhBerkas: aksi memerlukan foto/nota/berkas -> hanya "Ubah" (Mini App), tombol Lanjutkan tidak tampil
 *   dan eksekutor menolak walau token dipalsukan.
 * - $bisaUbah: Mini App punya formulir terisi untuk draf ini (?draft=<uuid>); false -> tombol Ubah disembunyikan.
 * - $responsRahasia: respons memuat rahasia (mis. token undangan) -> tidak pernah disimpan/di-log/diberikan ke LLM;
 *   ditampilkan langsung ke pengguna lewat pesan terlindungi.
 */
final class SpesifikasiEksekusi
{
    public readonly ?string $rute;

    public readonly string $metode;

    public readonly ?string $parameterRute;

    public readonly bool $kirimAiDraftId;

    public readonly bool $butuhBerkas;

    public readonly bool $bisaUbah;

    public readonly bool $responsRahasia;

    /**
     * @param  array{rute: ?string, metode: string, parameterRute?: ?string, kirimAiDraftId?: bool,
     *               butuhBerkas?: bool, bisaUbah?: bool, responsRahasia?: bool}  $data
     */
    private function __construct(array $data)
    {
        $this->rute = $data['rute'];
        $this->metode = $data['metode'];
        $this->parameterRute = $data['parameterRute'] ?? null;
        $this->kirimAiDraftId = $data['kirimAiDraftId'] ?? false;
        $this->butuhBerkas = $data['butuhBerkas'] ?? false;
        $this->bisaUbah = $data['bisaUbah'] ?? true;
        $this->responsRahasia = $data['responsRahasia'] ?? false;
    }

    /**
     * @param  array{parameterRute?: ?string, kirimAiDraftId?: bool, bisaUbah?: bool, responsRahasia?: bool}  $opsi
     */
    public static function rest(string $rute, string $metode, array $opsi = []): self
    {
        return new self(['rute' => $rute, 'metode' => strtoupper($metode)] + $opsi);
    }

    /** Aksi yang butuh berkas: hanya dapat diselesaikan di Mini App (Ubah). */
    public static function hanyaMiniApp(): self
    {
        return new self(['rute' => null, 'metode' => 'POST', 'butuhBerkas' => true]);
    }

    public function dapatDijalankan(): bool
    {
        return $this->rute !== null && ! $this->butuhBerkas;
    }
}
