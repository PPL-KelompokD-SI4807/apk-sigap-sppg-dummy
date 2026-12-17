<?php

namespace App\Services\Auth;

/** Inti respons galat: status HTTP, kode alasan mesin, dan pesan untuk pengguna. */
final class IntiGalatAuth
{
    public readonly int $status;

    public readonly string $alasan;

    public readonly string $message;

    public function __construct(int $status, string $alasan, string $message)
    {
        $this->status = $status;
        $this->alasan = $alasan;
        $this->message = $message;
    }

    /**
     * Badan respons galat sebelum field tambahan: message, errors (bila ada), alasan.
     *
     * @return array<string, mixed>
     */
    public function badan(DetailGalatAuth $detail): array
    {
        $body = ['message' => $this->message];

        if ($detail->errors !== null) {
            $body['errors'] = $detail->errors;
        }

        $body['alasan'] = $this->alasan;

        return $body;
    }
}
