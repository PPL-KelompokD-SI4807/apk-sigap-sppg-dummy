<?php

namespace App\Services\Ai\Tools;

/**
 * Validator ketat argumen tool (subset JSON Schema) untuk argumen dari model yang TIDAK tepercaya.
 *
 * Didukung: type (object, string, integer, number, boolean, array, null; atau daftar tipe),
 * properties, required, additionalProperties (default FALSE = properti tak dikenal ditolak;
 * boleh berupa skema), maxProperties, enum, minLength/maxLength (default maks 1000),
 * pattern, format (date Y-m-d, time H:i), minimum/maximum, items, maxItems (default 50).
 * Kedalaman maksimum 4 level. Pemeriksaan nilai skalar ada di PemeriksaSkalarArgumen dan
 * pembuangan argumen terlindungi di PenyaringArgumenTerlindungi. Kata kunci skema atau format
 * di luar yang didukung TIDAK diabaikan: argumen ditolak (fail closed) agar batasan yang salah
 * ketik tidak hilang diam-diam.
 */
final class ArgumentValidator
{
    public const MAX_DEPTH = 4;

    public const DEFAULT_MAX_STRING = 1000;

    public const DEFAULT_MAX_ITEMS = 50;

    public const DEFAULT_MAX_PROPERTIES = 40;

    /** Kata kunci skema yang ditegakkan (+ anotasi tanpa efek: description, title). */
    public const KEYWORDS = [
        'type', 'properties', 'required', 'additionalProperties', 'maxProperties', 'enum',
        'minLength', 'maxLength', 'pattern', 'format', 'minimum', 'maximum', 'items', 'minItems', 'maxItems',
        'description', 'title',
    ];

    public const FORMATS = ['date', 'time'];

    /**
     * Argumen terlindungi yang PALING JAUH dapat diizinkan oleh satu tool
     * (MenerimaArgumenTerlindungi), hanya di tingkat atas. Kunci lain (user_id, id, created_by,
     * ai_draft_id, telegram_id, dan sejenisnya) tidak pernah dapat diizinkan.
     */
    public const DAPAT_DIIZINKAN = ['role', 'unit', 'sppg_id'];

    /** @var list<string> galat validasi yang sedang berjalan (diisi check() dan turunannya) */
    private array $errors = [];

    /**
     * @param  array<string, mixed>  $schema
     * @return list<string> pesan galat (kosong = sah)
     */
    public function validate(array $schema, mixed $value): array
    {
        if (self::depthOf($value) > self::MAX_DEPTH) {
            return ['argumen: struktur terlalu dalam.'];
        }

        // Simpan-pulihkan agar validate() aman dipanggil bersarang pada instance yang sama.
        $sebelumnya = $this->errors;
        $this->errors = [];

        try {
            $this->check(new KonteksValidasiArgumen($schema, $value));

            return $this->errors;
        } finally {
            $this->errors = $sebelumnya;
        }
    }

    /** Kedalaman struktur array (skalar = 0), berhenti lebih awal di atas MAX_DEPTH. */
    private static function depthOf(mixed $value, int $level = 0): int
    {
        if (! is_array($value) || $level > self::MAX_DEPTH) {
            return $level;
        }

        $max = $level + 1;

        foreach ($value as $item) {
            $max = max($max, self::depthOf($item, $level + 1));
        }

        return $max;
    }

    private function check(KonteksValidasiArgumen $konteks): void
    {
        $schema = $konteks->schema;
        $value = $konteks->value;
        $label = $konteks->label();

        if ($konteks->depth > self::MAX_DEPTH) {
            $this->errors[] = "{$label}: struktur terlalu dalam.";

            return;
        }

        if (! $this->skemaDidukung($schema, $label)) {
            return;
        }

        $types = (array) ($schema['type'] ?? 'string');

        if ($value === null) {
            if (! in_array('null', $types, true)) {
                $this->errors[] = "{$label}: tidak boleh null.";
            }

            return;
        }

        $type = PemeriksaSkalarArgumen::cocokTipe($types, $value);

        if ($type === null) {
            $this->errors[] = "{$label}: tipe harus ".implode('|', $types).'.';

            return;
        }

        if (isset($schema['enum']) && is_array($schema['enum']) && ! in_array($value, $schema['enum'], true)) {
            $this->errors[] = "{$label}: nilai tidak diizinkan.";

            return;
        }

        match ($type) {
            'object' => $this->checkObject($konteks),
            'array' => $this->checkArray($konteks),
            'string' => $this->errors = [...$this->errors, ...PemeriksaSkalarArgumen::periksaString($schema, $value, $label)],
            'integer', 'number' => $this->errors = [...$this->errors, ...PemeriksaSkalarArgumen::periksaAngka($schema, $value, $label)],
            default => null,
        };
    }

    /**
     * Kata kunci dan format skema harus yang didukung; selain itu argumen ditolak
     * (fail closed) dan galatnya dicatat.
     *
     * @param  array<string, mixed>  $schema
     */
    private function skemaDidukung(array $schema, string $label): bool
    {
        $unknown = array_diff(array_map('strval', array_keys($schema)), self::KEYWORDS);

        if ($unknown !== []) {
            $this->errors[] = "{$label}: skema memakai kata kunci tidak didukung (".implode(', ', $unknown).').';

            return false;
        }

        if (isset($schema['format']) && ! in_array($schema['format'], self::FORMATS, true)) {
            $this->errors[] = "{$label}: format skema tidak didukung.";

            return false;
        }

        return true;
    }

    private function checkObject(KonteksValidasiArgumen $konteks): void
    {
        $schema = $konteks->schema;
        $value = $konteks->value;
        $max = (int) ($schema['maxProperties'] ?? self::DEFAULT_MAX_PROPERTIES);

        if (count($value) > $max) {
            $this->errors[] = $konteks->label().": maksimal {$max} properti.";

            return;
        }

        $this->cekWajib($konteks);

        foreach ($value as $key => $item) {
            $this->checkProperti($konteks, $key, $item);
        }
    }

    /** Satu properti objek terhadap skema propertinya atau aturan properti tambahan. */
    private function checkProperti(KonteksValidasiArgumen $konteks, string|int $key, mixed $item): void
    {
        $properties = (array) ($konteks->schema['properties'] ?? []);
        $additional = $konteks->schema['additionalProperties'] ?? false;

        if (! is_string($key) || preg_match('/^[a-zA-Z0-9_]{1,64}$/', $key) !== 1) {
            $this->errors[] = 'nama argumen tidak valid.';

            return;
        }

        if (array_key_exists($key, $properties)) {
            $this->check($konteks->anak((array) $properties[$key], $item, $key));
        } elseif (is_array($additional)) {
            $this->check($konteks->anak($additional, $item, $key));
        } elseif ($additional !== true) {
            $this->errors[] = $konteks->anak([], $item, $key)->path.': argumen tidak dikenal.';
        }
    }

    private function checkArray(KonteksValidasiArgumen $konteks): void
    {
        $schema = $konteks->schema;
        $value = $konteks->value;
        $max = (int) ($schema['maxItems'] ?? self::DEFAULT_MAX_ITEMS);
        $min = (int) ($schema['minItems'] ?? 0);

        if (count($value) > $max || count($value) < $min) {
            $this->errors[] = $konteks->label().": jumlah item harus {$min}-{$max}.";

            return;
        }

        $items = (array) ($schema['items'] ?? ['type' => 'string']);

        foreach ($value as $i => $item) {
            $this->check($konteks->anak($items, $item, $i));
        }
    }

    /** Properti wajib skema objek yang tidak ada pada nilai. */
    private function cekWajib(KonteksValidasiArgumen $konteks): void
    {
        foreach ((array) ($konteks->schema['required'] ?? []) as $required) {
            if (! array_key_exists($required, $konteks->value)) {
                $this->errors[] = ($konteks->path === '' ? '' : $konteks->path.'.')."{$required}: wajib diisi.";
            }
        }
    }
}
