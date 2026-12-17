<?php

namespace Tests\Unit;

/** Pembaca konfigurasi nginx untuk pagar regresi header keamanan (Mini App dan web). */
trait MembacaHeaderNginx
{
    /** @return list<string> nilai add_header $nama pada snippet $berkas (relatif dari akar proyek) */
    private function headerDari(string $berkas, string $nama): array
    {
        $isi = file_get_contents(base_path($berkas));
        preg_match_all('/^add_header\s+'.preg_quote($nama, '/').'\s+"([^"]*)"/mi', $isi, $m);

        return $m[1];
    }

    /** Isi blok location yang cocok dengan $pola pada berkas konfigurasi $berkas. */
    private function blokLocation(string $berkas, string $pola): string
    {
        $app = file_get_contents(base_path($berkas));
        $this->assertSame(1, preg_match('/'.$pola.'\s*\{(.*?)\n\}/s', $app, $m), $pola);

        return $m[1];
    }
}
