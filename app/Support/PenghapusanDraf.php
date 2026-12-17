<?php

namespace App\Support;

/**
 * Identitas target penghapusan yang terikat draf hapus AI (AiDraftConfirmer):
 * modul draf, id record yang dihapus, dan nama resource bila modul punya
 * beberapa resource. Menggantikan tiga parameter lepas yang selalu berjalan
 * bersama pada ApiController::hapusDenganDraf().
 */
final readonly class PenghapusanDraf
{
    public string $modul;

    public int $targetId;

    public ?string $resource;

    public function __construct(string $modul, int $targetId, ?string $resource = null)
    {
        $this->modul = $modul;
        $this->targetId = $targetId;
        $this->resource = $resource;
    }
}
