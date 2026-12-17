<?php

namespace App\Services\Ai\Tools;

/**
 * Satu simpul pemeriksaan argumen tool: skema subset JSON Schema, nilai tak tepercaya dari
 * model, jalur kolomnya, dan kedalaman bersarangnya (ArgumentValidator).
 */
final class KonteksValidasiArgumen
{
    public string $path = '';

    public int $depth = 0;

    /** @param array<string, mixed> $schema */
    public function __construct(
        public readonly array $schema,
        public readonly mixed $value,
    ) {}

    /** Label kolom untuk pesan galat (akar argumen tanpa jalur). */
    public function label(): string
    {
        return $this->path === '' ? 'argumen' : $this->path;
    }

    /**
     * Simpul anak untuk satu properti/item di bawah simpul ini.
     *
     * @param  array<string, mixed>  $schema
     */
    public function anak(array $schema, mixed $value, string|int $kunci): self
    {
        $anak = new self($schema, $value);
        $anak->path = ($this->path === '' ? '' : $this->path.'.').$kunci;
        $anak->depth = $this->depth + 1;

        return $anak;
    }
}
