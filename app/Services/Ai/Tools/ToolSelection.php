<?php

namespace App\Services\Ai\Tools;

/**
 * Hasil ToolSelector: tool yang DITAWARKAN ke model untuk satu pesan (selalu subset
 * ToolRegistry::forUser()) beserta skemanya. Tool di luar $tools ditolak walau masih hak peran.
 */
final class ToolSelection
{
    /** @var array<string, AiTool> */
    public readonly array $tools;

    /** @var list<array{name: string, description: string, input_schema: array<string, mixed>}> */
    public readonly array $schemas;

    public readonly bool $active;

    public readonly int $fullTokens;

    public readonly int $selectedTokens;

    /** @var list<string> label modul hak peran yang tidak ditawarkan (untuk prompt) */
    public readonly array $otherModules;

    /**
     * @param  array{tools: array<string, AiTool>, schemas: list<array{name: string, description: string, input_schema: array<string, mixed>}>,
     *               active: bool, fullTokens: int, selectedTokens: int, otherModules?: list<string>}  $data
     */
    public function __construct(array $data)
    {
        $this->tools = $data['tools'];
        $this->schemas = $data['schemas'];
        $this->active = $data['active'];
        $this->fullTokens = $data['fullTokens'];
        $this->selectedTokens = $data['selectedTokens'];
        $this->otherModules = $data['otherModules'] ?? [];
    }
}
