<?php

namespace App\Services\Ai\Drafts;

/** Hasil validasi dry-run payload draf terhadap Form Request modul. */
final class DraftValidationResult
{
    public readonly bool $authorized;

    /** @var array<string, list<string>> galat per field (kunci Laravel, mis. "items.0.jumlah") */
    public readonly array $errors;

    /** @var array<string, float> keyakinan per field tingkat atas (0 = perlu dicek) */
    public readonly array $confidence;

    /** @var array<string, mixed> subset payload yang lolos validasi */
    public readonly array $valid;

    /** @var list<string>|null kunci tingkat atas yang diatur Form Request (null = tidak diketahui) */
    public readonly ?array $ruleKeys;

    /**
     * @param  array{authorized: bool, errors?: array<string, list<string>>, confidence?: array<string, float>,
     *               valid?: array<string, mixed>, ruleKeys?: list<string>|null}  $data
     */
    public function __construct(array $data)
    {
        $this->authorized = $data['authorized'];
        $this->errors = $data['errors'] ?? [];
        $this->confidence = $data['confidence'] ?? [];
        $this->valid = $data['valid'] ?? [];
        $this->ruleKeys = $data['ruleKeys'] ?? null;
    }

    /**
     * Saring payload ke kunci yang diatur Form Request. Kunci lain (mis. total/status/satuan yang diisi server)
     * tidak pernah disimpan di ai_drafts.payload walau lolos tahap sebelumnya (R-06b-2 L1).
     *
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function saring(array $payload): array
    {
        return $this->ruleKeys === null ? $payload : array_intersect_key($payload, array_flip($this->ruleKeys));
    }

    public function passes(): bool
    {
        return $this->authorized && $this->errors === [];
    }

    /** @return list<string> field tingkat atas yang perlu dicek (galat atau keyakinan rendah). */
    public function needsReview(float $threshold): array
    {
        $fields = array_map(fn ($k) => explode('.', (string) $k)[0], array_keys($this->errors));

        foreach ($this->confidence as $field => $score) {
            if ($score < $threshold) {
                $fields[] = $field;
            }
        }

        return array_values(array_unique($fields));
    }
}
