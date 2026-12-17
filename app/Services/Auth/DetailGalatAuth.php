<?php

namespace App\Services\Auth;

/** Detail opsional respons galat: errors per field, field tambahan badan, dan header. */
final class DetailGalatAuth
{
    /** @var array<string, list<string>>|null */
    public readonly ?array $errors;

    /** @var array<string, mixed> */
    public readonly array $tambahan;

    /** @var array<string, string> */
    public readonly array $headers;

    /**
     * @param  array<string, list<string>>|null  $errors
     * @param  array<string, mixed>  $tambahan
     * @param  array<string, string>  $headers
     */
    public function __construct(?array $errors = null, array $tambahan = [], array $headers = [])
    {
        $this->errors = $errors;
        $this->tambahan = $tambahan;
        $this->headers = $headers;
    }

    /**
     * Header respons akhir: header khusus ditambah larangan cache.
     *
     * @return array<string, string>
     */
    public function headersAkhir(): array
    {
        return $this->headers + ['Cache-Control' => 'no-store, private'];
    }
}
