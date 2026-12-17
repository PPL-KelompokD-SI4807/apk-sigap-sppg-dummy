<?php

namespace App\Services\Ai\Tools\Concerns;

use App\Models\User;
use App\Services\Ai\Drafts\DraftService;
use App\Services\Ai\Drafts\DraftValidator;
use App\Services\Ai\Drafts\GalatDraf;
use App\Services\Ai\Referensi\PilihanReferensiDraf;
use App\Services\Ai\Tools\ToolContext;
use App\Services\Ai\Tools\ToolResult;
use Illuminate\Database\Eloquent\Model;

/**
 * Langkah pembuatan AiDraft pada pipeline execute() tool tulis (bagian WriteDraftTool):
 * keyakinan model, penanda internal payload, target yang lolos Policy, validasi dry-run
 * Form Request, dan penyaringan galat slot pilihan tertunda.
 *
 * Memakai properti dan hook kelas pemakai: $action, $module, formRequest(), routeParameter(),
 * targetDariArgumen(), izinkanTarget(), eksekusi(), draftAction(), sidikTarget(), name().
 */
trait PembuatanDrafTool
{
    /**
     * Skor keyakinan model dari argumen (dibuang dari argumen agar tidak masuk payload).
     *
     * @param  array<string, mixed>  $arguments
     * @return array<string, mixed>
     */
    private function ambilKeyakinan(array &$arguments): array
    {
        $confidence = $arguments['keyakinan'] ?? null;
        $confidence = is_array($confidence) ? $confidence : [];
        unset($arguments['keyakinan']);

        return $confidence;
    }

    /**
     * Penanda internal payload draf: sub-modul (`_resource`), pilihan rujukan ambigu (disimpan server,
     * ID kandidat saja, dipilih pengguna lewat tombol; draf tidak dapat dijalankan dari chat selama
     * masih ada pilihan tertunda), dan galat per kolom (`_galat`).
     *
     * @param  array<string, mixed>  $payload
     * @param  list<array<string, mixed>>  $pilihan
     * @param  array<string, list<string>>  $galat
     * @return array<string, mixed>
     */
    private function penandaPayload(array $payload, array $pilihan, array $galat): array
    {
        if (($resource = $this->draftResource()) !== null) {
            $payload['_resource'] = $resource;
        }

        if ($pilihan !== []) {
            $payload[PilihanReferensiDraf::KUNCI] = $pilihan;
        }

        if ($galat !== []) {
            $payload[GalatDraf::KUNCI] = $galat;
        }

        return $payload;
    }

    /**
     * Target draf ubah/hapus yang sudah lolos Policy per record; null untuk buat baru.
     * ToolResult = berhenti tanpa draf (tidak ditemukan / tidak berhak / rujukan ditolak subkelas).
     *
     * @param  array<string, mixed>  $arguments  `target_id` dibuang dari argumen
     */
    private function targetUntukDraf(User $user, array &$arguments): Model|ToolResult|null
    {
        if ($this->action === 'C') {
            return null;
        }

        $target = $this->targetDariArgumen($user, $arguments);
        unset($arguments['target_id']);

        if ($target instanceof ToolResult) {
            return $target;
        }

        if ($target === null) {
            return ToolResult::invalid('Data yang dimaksud tidak ditemukan.');
        }

        return $this->izinkanTarget($user, $target)
            ? $target
            : ToolResult::denied('Anda tidak berhak mengubah/menghapus data ini.');
    }

    /**
     * Validasi dry-run payload dengan Form Request modul (bila ada): payload disaring ke kunci yang
     * diatur Form Request. Galat form digabung ke galat draf oleh pemanggil (execute()).
     *
     * @param  array{0: array<string, mixed>, 1: array<string, mixed>}  $payloadDanKeyakinan  [payload, keyakinan model]
     * @return ToolResult|array{0: array<string, mixed>, 1: array<string, float>, 2: array<string, list<string>>|null}
     *                                                                                                                 ToolResult = tidak berhak (authorized=false); selain itu [payload, skor, galat form]
     *                                                                                                                 dengan galat form null bila modul tidak memakai Form Request (hapus)
     */
    private function validasiPayload(User $user, array $payloadDanKeyakinan, ?Model $target): ToolResult|array
    {
        [$payload, $confidence] = $payloadDanKeyakinan;
        if ($this->formRequest() === null) {
            return [$payload, [], null];
        }

        $routeParameters = $target !== null && $this->routeParameter() !== null ? [$this->routeParameter() => $target] : [];
        $result = app(DraftValidator::class)->validate($this->formRequest(), $payload, $user, ['routeParameters' => $routeParameters, 'modelConfidence' => $confidence]);

        if (! $result->authorized) {
            return ToolResult::denied();
        }

        // Hanya kunci yang diatur Form Request yang disimpan di draf (kunci isian server dibuang).
        return [$result->saring($payload), $result->confidence, $result->errors];
    }

    /**
     * Galat untuk hasil tool ke LLM: galat baris placeholder slot pilihan tertunda (mis. `bahan.1.bahan_baku_id` wajib
     * diisi) dibuang karena pengguna memilihnya lewat tombol; LLM tidak perlu (dan tidak boleh) mengisinya sendiri.
     * Galat lengkap tetap ada di draf/API (AiDraftResource `errors`, kontrak Mini App).
     *
     * @param  array<string, list<string>>  $errors
     * @param  list<array<string, mixed>>  $pilihan
     * @return array<string, list<string>>
     */
    private static function tanpaGalatSlot(array $errors, array $pilihan): array
    {
        $awalan = [];

        foreach ($pilihan as $slot) {
            $slot += ['kolom' => null, 'indeks' => null];
            ['kolom' => $kolom, 'indeks' => $indeks] = $slot;

            if (is_string($kolom) && is_int($indeks)) {
                $awalan[] = $kolom.'.'.$indeks;
            }
        }

        return array_filter($errors, function ($kunci) use ($awalan): bool {
            foreach ($awalan as $a) {
                if ((string) $kunci === $a || str_starts_with((string) $kunci, $a.'.')) {
                    return false;
                }
            }

            return true;
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Validasi dry-run payload lalu gabungkan galat Form Request ke galat draf: skor keyakinan
     * hanya untuk kunci yang dipertahankan (payload tersaring + kolom bergalat), kolom bergalat
     * dikosongkan. ToolResult = berhenti tanpa draf (tidak berhak).
     *
     * @param  array{payload: array<string, mixed>, confidence: array<string, mixed>, target: ?Model, galat: array<string, list<string>>, pilihan: list<array<string, mixed>>}  $isi
     * @return ToolResult|array{0: array<string, mixed>, 1: array<string, float>, 2: array<string, list<string>>, 3: array<string, list<string>>}
     */
    private function validasiDanGalat(User $user, array $isi): ToolResult|array
    {
        ['payload' => $payload, 'confidence' => $confidence, 'target' => $target, 'galat' => $galat, 'pilihan' => $pilihan] = $isi;
        $validasi = $this->validasiPayload($user, [$payload, $confidence], $target);

        if ($validasi instanceof ToolResult) {
            return $validasi;
        }

        [$payload, $scores, $errors] = $validasi;

        if ($errors === null) {
            return [$payload, $scores, [], $galat];
        }

        $dipertahankan = array_merge(array_keys($payload), array_map(fn ($k) => explode('.', (string) $k)[0], array_keys($errors)), array_map(fn ($k) => explode('.', (string) $k)[0], array_keys($galat)));
        $scores = array_intersect_key($scores, array_flip($dipertahankan));

        // Galat Form Request (selain baris placeholder pilihan tertunda, yang dipilih lewat tombol) = perlu diperbaiki.
        $galat = GalatDraf::gabung($galat, GalatDraf::bersihkan(self::tanpaGalatSlot($errors, $pilihan)));

        return [GalatDraf::kosongkan($payload, $galat), $scores, $errors, $galat];
    }

    /**
     * Simpan AiDraft pending dari payload final dan susun hasil toolnya: masukan salah berhenti
     * di server (tanpa bertanya balik lewat LLM), pengguna memperbaiki di Mini App.
     *
     * @param  array{payload: array<string, mixed>, scores: array<string, float>, target: ?Model, galat: array<string, list<string>>, errors: array<string, list<string>>, pilihan: list<array<string, mixed>>, infoPilihan: list<array<string, mixed>>}  $isi
     */
    private function buatDraf(User $user, ToolContext $context, array $isi): ToolResult
    {
        ['payload' => $payload, 'scores' => $scores, 'target' => $target, 'galat' => $galat,
            'errors' => $errors, 'pilihan' => $pilihan, 'infoPilihan' => $infoPilihan] = $isi;
        $payload = $this->penandaPayload($payload, $pilihan, $galat);
        $draft = app(DraftService::class)->create([
            'user' => $user,
            'module' => $this->module,
            'action' => $this->draftAction(),
            'payload' => $payload,
            'confidence' => $scores,
            'interactionId' => $context->interactionId,
            'targetId' => $target?->getKey(),
            'tool' => $this->name(),
            'sidikTarget' => $target === null ? null : $this->sidikTarget($target),
        ]);

        if ($galat !== []) {
            return ToolResult::perbaiki($draft, $galat);
        }

        return ToolResult::draft($draft, self::tanpaGalatSlot($errors, $pilihan), $pilihan === [] && ($this->eksekusi()?->dapatDijalankan() ?? false), $infoPilihan);
    }

    /**
     * Rujukan nama diselesaikan server dan galat kolomnya digabung galat argumen dari
     * konteks tool (skema / penolakan penyedia, kolomnya sudah dibuang di PenjalanToolAi).
     *
     * @param  array<string, mixed>  $arguments
     * @return ToolResult|array{0: array<string, mixed>, 1: list<array<string, mixed>>, 2: list<array<string, mixed>>, 3: array<string, list<string>>}
     */
    private function siapkanRujukan(User $user, array $arguments, ToolContext $context): ToolResult|array
    {
        $rujukan = $this->rujukan($user, $arguments, $context);

        if ($rujukan instanceof ToolResult) {
            return $rujukan;
        }

        [$arguments, $pilihan, $infoPilihan] = $rujukan;
        $galat = GalatDraf::gabung(GalatDraf::bersihkan($context->galatArgumen), GalatDraf::bersihkan($rujukan[3] ?? []));

        return [$arguments, $pilihan, $infoPilihan, $galat];
    }

    /**
     * Awal pipeline execute(): keyakinan model diambil, target ubah/hapus dicari dan dicek
     * Policy, lalu rujukan nama diselesaikan server. ToolResult = berhenti tanpa draf.
     *
     * @param  array<string, mixed>  $arguments
     * @return ToolResult|array{0: array<string, mixed>, 1: ?Model, 2: array<string, mixed>, 3: list<array<string, mixed>>, 4: list<array<string, mixed>>, 5: array<string, list<string>>}
     *                                                                                                                                                                                     [keyakinan, target, argumen, pilihan tertunda, info pilihan, galat kolom]
     */
    private function siapkanAwal(User $user, array $arguments, ToolContext $context): ToolResult|array
    {
        $confidence = $this->ambilKeyakinan($arguments);
        $target = $this->targetUntukDraf($user, $arguments);

        if ($target instanceof ToolResult) {
            return $target;
        }

        $siap = $this->siapkanRujukan($user, $arguments, $context);

        return $siap instanceof ToolResult ? $siap : [$confidence, $target, ...$siap];
    }

    /** Skema argumen tool tulis: kolom form subkelas, target_id untuk ubah/hapus, dan keyakinan model. */
    public function parameters(): array
    {
        $fields = $this->fields();
        ['properties' => $properties] = $fields;
        $required = $fields['required'] ?? [];

        if ($this->action !== 'C') {
            $properties = ['target_id' => ['type' => 'integer', 'minimum' => 1, 'description' => 'ID data yang akan diubah/dihapus (dari tool cari_*).']] + $properties;
            $required = array_values(array_unique(array_merge(['target_id'], $required)));
        }

        $properties['keyakinan'] = [
            'type' => 'object',
            'description' => 'Opsional. Keyakinan 0-1 per nama kolom yang Anda isi (mis. {"nama": 0.9}). Beri nilai rendah bila tulisan nota/suara kurang jelas.',
            'additionalProperties' => ['type' => 'number', 'minimum' => 0, 'maximum' => 1],
        ];

        return ['type' => 'object', 'properties' => $properties, 'required' => $required, 'additionalProperties' => false];
    }
}
