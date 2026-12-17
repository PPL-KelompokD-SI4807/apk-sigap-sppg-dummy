<?php

namespace App\Events;

/**
 * Isi properti readonly event dari array muatan skalar (kunci = nama properti).
 * Bentuk array didokumentasikan per event lewat docblock konstruktornya;
 * trait ini hanya menghilangkan penugasan berulang yang identik di semua event.
 */
trait IsiMuatanEvent
{
    /** @param array<string, mixed> $data */
    protected function isiMuatan(array $data): void
    {
        foreach ($data as $properti => $nilai) {
            $this->$properti = $nilai;
        }
    }
}
