<?php

namespace App\Services\Ai\Llm;

/** Pemetaan ringkasan galat penyedia yang sudah disaring ke kategori LlmException. */
final class KategoriGalatPenyedia
{
    /**
     * @param  array<string, mixed>  $info
     * @return array{0: mixed, 1: mixed, 2: mixed, 3: mixed, 4: mixed} [tipe, tool, masalah, jalur, argumen] dari info penyedia
     */
    public static function infoTool(array $info): array
    {
        return [$info['tipe'] ?? null, $info['tool'] ?? null, $info['masalah'] ?? [], $info['jalur'] ?? [], $info['argumen'] ?? null];
    }

    public static function dari(int $status, mixed $kode, mixed $batas, string $kategoriDasar): string
    {
        return match (true) {
            // Konteks/permintaan melebihi batas model = terlalu besar (bukan "tidak tersedia").
            $status === 400 && in_array($kode, LlmException::KODE_TERLALU_BESAR, true) => LlmException::TERLALU_BESAR,
            // 429 batas HARIAN (token/permintaan per hari) = kuota habis, bukan lonjakan sesaat.
            $status === 429 && in_array($batas, [LlmException::BATAS_TPD, LlmException::BATAS_RPD], true) => LlmException::KUOTA,
            default => $kategoriDasar,
        };
    }
}
