<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Requests\Lampiran\StoreLampiranRequest;
use App\Http\Resources\LampiranResource;
use App\Models\Lampiran;
use App\Services\Auth\GalatAuth;
use App\Services\Storage\KlasifikasiLampiran;
use App\Services\Storage\PengikatLampiran;
use App\Services\Storage\PenjagaLampiranInduk;
use App\Services\Storage\SecureUploadService;
use App\Services\Storage\TujuanLampiran;
use App\Services\Storage\TujuanLampiranTertunda;
use App\Support\LampiranTersembunyi;
use App\Support\Rbac;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Unggah lampiran tambahan ke record modul dan sajikan berkas secara privat.
 *
 * - GET /lampiran/{id}: Lampiran ber-SppgScope (SPPG lain -> 404), induk harus ada di allowlist
 *   dan belum dihapus (-> 404), lalu Policy view induk (-> 403), lalu modul yang lampirannya
 *   disembunyikan dari peran pengguna (unggahan.modul.*.sembunyikan_dari_peran -> 403
 *   `lampiran_disembunyikan`, mis. foto keluhan/mutu untuk investor). Header tetap dan generik.
 * - POST /lampiran: induk dicari ber-scope (-> 404), hak config('unggahan.modul.*.ability')
 *   pada induk (-> 403), berkas diverifikasi SecureUploadService (-> 422).
 *   Tanpa lampiranable_id (modul 'tertunda'): berkas disimpan belum terikat (hak C/U modul, -> 403),
 *   lalu diikat lewat lampiran_ids pada store/update modul. Lampiran belum terikat hanya dapat
 *   dibaca pengunggahnya. Unggahan tertunda aktif per pengguna dibatasi (maks_tertunda_per_pengguna).
 * - Jumlah lampiran per record dibatasi 'maks' (default PengikatLampiran::MAKS_DEFAULT), dihitung
 *   di dalam transaksi dengan baris induk terkunci.
 */
class LampiranController extends ApiController
{
    /** Batas bawaan unggahan tertunda (belum diikat) per pengguna. */
    public const MAKS_TERTUNDA = 10;

    public function __construct(
        private readonly SecureUploadService $unggahan,
        private readonly PenjagaLampiranInduk $penjaga,
    ) {}

    public function show(Request $request, Lampiran $lampiran): Response
    {
        if ($lampiran->lampiranable_type === null) {
            // Belum terikat: hanya pengunggah (LampiranPolicy); selain itu 404 agar keberadaannya tidak bocor.
            abort_unless($request->user()->can('view', $lampiran), 404);
        } else {
            $induk = $this->unggahan->induk($lampiran);
            abort_if($induk === null, 404);
            $this->authorize('view', $induk);

            // R06a-S-05: foto keluhan/mutu tidak disajikan ke peran tertentu (investor) walau boleh membaca induk.
            if (LampiranTersembunyi::untuk($request->user(), $this->unggahan->slugModul((string) $lampiran->lampiranable_type))) {
                throw GalatAuth::respons(GalatAuth::inti(403, LampiranTersembunyi::ALASAN, 'Foto lampiran tidak ditampilkan untuk peran Anda.'));
            }
        }

        $isi = $this->unggahan->baca($lampiran);
        abort_if($isi === null, 404);

        $ext = (string) config('unggahan.mime.'.$lampiran->mime);

        return response($isi, 200, [
            'Content-Type' => $lampiran->mime,
            'Content-Length' => (string) strlen($isi),
            'Content-Disposition' => 'inline; filename="lampiran.'.$ext.'"',
            'X-Content-Type-Options' => 'nosniff',
            'Cache-Control' => 'private, no-store',
            'Content-Security-Policy' => "default-src 'none'; sandbox",
            'Cross-Origin-Resource-Policy' => 'same-origin',
        ]);
    }

    public function store(StoreLampiranRequest $request): JsonResponse
    {
        $data = $request->validated();
        [$def, $kategori] = $this->definisiModul($data);
        $user = $request->user();

        if (! isset($data['lampiranable_id'])) {
            return $this->simpanTertunda($request, $data);
        }

        $induk = $def['model']::query()->find((int) $data['lampiranable_id']);
        abort_if($induk === null, 404);
        $this->authorize($def['ability'] ?? 'update', $induk);

        $maks = (int) ($def['maks'] ?? PengikatLampiran::MAKS_DEFAULT);
        $gambar = $this->unggahan->siapkan($request->file('berkas'), 'berkas');

        $lampiran = DB::transaction(function () use ($gambar, $induk, $data, $user, $kategori, $maks) {
            // Kunci baris induk agar dua unggahan bersamaan tidak sama-sama lolos batas jumlah. Induk berversi
            // (pembelian, pengeluaran) juga diperiksa ulang statusnya dan versinya dinaikkan (R-06b-2 M1/M2).
            $this->penjaga->kunciDanPeriksa($induk);

            if ($induk->lampirans()->count() >= $maks) {
                throw ValidationException::withMessages(['lampiranable_id' => ["Jumlah lampiran maksimal {$maks} per data."]]);
            }

            return $this->unggahan->simpan($gambar, new TujuanLampiran($induk, new KlasifikasiLampiran($data['modul'], $kategori), $user));
        });

        return (new LampiranResource($lampiran))->response()->setStatusCode(201);
    }

    /**
     * Definisi modul unggahan dari config + kategori efektif (input atau kategori pertama modul).
     *
     * @param  array<string, mixed>  $data
     * @return array{array<string, mixed>, ?string}
     */
    private function definisiModul(array $data): array
    {
        $def = (array) config('unggahan.modul.'.$data['modul']);
        $kategori = $data['kategori'] ?? (is_array($def['kategori'] ?? null) ? $def['kategori'][0] : null);

        return [$def, $kategori];
    }

    /** @param array<string, mixed> $data */
    private function simpanTertunda(StoreLampiranRequest $request, array $data): JsonResponse
    {
        [$def, $kategori] = $this->definisiModul($data);
        $modul = $data['modul'];
        $user = $request->user();

        if (! ($def['tertunda'] ?? false)) {
            throw ValidationException::withMessages(['lampiranable_id' => ['ID record induk wajib diisi untuk modul ini.']]);
        }

        $rbac = (string) $def['rbac'];
        abort_unless(Rbac::can($user, $rbac, 'C') || Rbac::can($user, $rbac, 'U'), 403);

        $sppgId = $user->isAdmin() ? (int) $request->validated('sppg_id') : (int) $user->sppg_id;
        abort_if($sppgId < 1, 403);

        $gambar = $this->unggahan->siapkan($request->file('berkas'), 'berkas');

        $lampiran = DB::transaction(function () use ($gambar, $sppgId, $modul, $user, $kategori) {
            $this->periksaKuotaTertunda($user);

            return $this->unggahan->simpanTertunda($gambar, new TujuanLampiranTertunda($sppgId, new KlasifikasiLampiran($modul, $kategori), $user));
        });

        return (new LampiranResource($lampiran))->response()->setStatusCode(201);
    }

    /** Kunci baris pengguna lalu periksa kuota unggahan tertunda aktif (tanpa race). */
    private function periksaKuotaTertunda(mixed $user): void
    {
        $user->newQueryWithoutScopes()->whereKey($user->getKey())->lockForUpdate()->first();
        $maks = (int) config('unggahan.maks_tertunda_per_pengguna', self::MAKS_TERTUNDA);

        $aktif = Lampiran::query()->withoutGlobalScopes()
            ->whereNull('lampiranable_type')
            ->where('uploaded_by', $user->getKey())
            ->count();

        if ($aktif >= $maks) {
            throw ValidationException::withMessages(['berkas' => ["Maksimal {$maks} foto belum tersimpan. Simpan atau tunggu foto sebelumnya kedaluwarsa."]]);
        }
    }
}
