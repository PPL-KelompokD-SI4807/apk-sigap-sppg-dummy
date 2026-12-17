<?php

namespace Tests\Support;

use App\Services\Auth\SesiWeb;
use Illuminate\Http\UploadedFile;
use Illuminate\Testing\TestResponse;

/**
 * Permintaan "browser" untuk tes jalur cookie web: cookie dan header persis seperti
 * yang diberikan (tanpa header bawaan tes). Dipakai bersama tes login web, browser
 * tepercaya, sesi cookie, dan sapuan rute CRUD agar cara mengirimnya tidak disalin.
 *
 * Opsi:
 * - cookies: cookie persis yang dikirim (array nama => nilai)
 * - sesi: nilai cookie sesi web; cookie sesi dibuatkan dari nilai ini
 * - headers: header tambahan di atas Accept (dan Content-Type/User-Agent bila ada)
 * - body: badan JSON, atau parameter formulir bila files diberikan (multipart)
 * - ua: User-Agent yang dikirim
 * - csrf: mode rute CRUD — tambah Origin + X-Sigap-Klien: web, dan X-CSRF-Token
 *   turunan sesi kecuali csrf=false (untuk menguji penolakan CSRF)
 * - files: berkas unggahan; kehadirannya membuat permintaan multipart
 */
trait PermintaanWeb
{
    /**
     * @param  array{
     *     cookies?: array<string, string>,
     *     sesi?: ?string,
     *     headers?: array<string, string>,
     *     body?: array<string, mixed>,
     *     ua?: string,
     *     csrf?: bool,
     *     files?: array<string, UploadedFile>,
     * }  $opsi
     */
    protected function web(string $method, string $uri, array $opsi = []): TestResponse
    {
        $this->app['auth']->forgetGuards();
        $this->flushHeaders();

        $modeCrud = array_key_exists('csrf', $opsi);
        $files = $opsi['files'] ?? [];
        $multipart = $files !== [];
        $body = $opsi['body'] ?? [];

        $cookies = $opsi['cookies']
            ?? (($opsi['sesi'] ?? null) === null ? [] : [SesiWeb::namaCookieSesi() => $opsi['sesi']]);

        $headers = $this->headerPermintaanWeb($opsi, $modeCrud);

        $server = $this->transformHeadersToServerVars($headers);

        if ($modeCrud && ! $multipart) {
            $server['CONTENT_TYPE'] = 'application/json';
        }

        return $this->call(
            $method, $uri, $multipart ? $body : [], $cookies, $files, $server,
            $multipart ? null : (string) json_encode($body),
        );
    }

    /**
     * Header persis permintaan browser: Accept selalu ada; Content-Type JSON kecuali mode CRUD
     * (di sana CONTENT_TYPE dipasang lewat server vars), Origin + penanda klien web pada mode
     * CRUD, dan X-CSRF-Token turunan sesi kecuali sengaja dimatikan.
     *
     * @param  array<string, mixed>  $opsi
     * @return array<string, string>
     */
    private function headerPermintaanWeb(array $opsi, bool $modeCrud): array
    {
        $headers = ['Accept' => 'application/json'];

        if (! $modeCrud) {
            $headers['Content-Type'] = 'application/json';
        }

        if (isset($opsi['ua'])) {
            $headers['User-Agent'] = $opsi['ua'];
        }

        if ($modeCrud) {
            $headers += ['Origin' => 'http://localhost', 'X-Sigap-Klien' => 'web'];
        }

        $headers += $opsi['headers'] ?? [];

        if ($modeCrud && $opsi['csrf']) {
            $headers['X-CSRF-Token'] = SesiWeb::csrfSesi((string) $opsi['sesi']);
        }

        return $headers;
    }
}
