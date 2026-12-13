<?php

namespace Tests\Browser\Support;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\LoadConfiguration;
use Illuminate\Http\Client\Request;
use Illuminate\Support\Facades\Http;
use RuntimeException;

final class LingkunganDusk
{
    public const HOST = '127.0.0.1';

    public static function alamatLokal(): string
    {
        $socket = stream_socket_server('tcp://'.self::HOST.':0');
        if ($socket === false) {
            throw new RuntimeException('Tidak bisa mengambil port lokal untuk Dusk.');
        }

        $alamat = stream_socket_get_name($socket, false);
        fclose($socket);
        if (! is_string($alamat)) {
            throw new RuntimeException('Alamat pengujian Dusk tidak tersedia.');
        }

        return $alamat;
    }

    public static function buatAplikasi(string $database, string $url, string $appKey): Application
    {
        // Abaikan konfigurasi cache proyek dan berkas lingkungan utama.
        $cache = [
            'APP_CONFIG_CACHE' => $database.'.config.php',
            'APP_ROUTES_CACHE' => $database.'.routes.php',
        ];
        foreach ($cache as $nama => $path) {
            $_ENV[$nama] = $_SERVER[$nama] = $path;
        }

        $app = require dirname(__DIR__, 3).'/bootstrap/app.php';
        $app->useEnvironmentPath(__DIR__)->loadEnvironmentFrom('dusk.local');

        $app->afterBootstrapping(LoadConfiguration::class, function (Application $app) use ($database, $url, $appKey): void {
            $app->detectEnvironment(fn (): string => 'local');
            $app['config']->set([
                'app.env' => 'local',
                'app.key' => $appKey,
                'app.url' => $url,
                'app.locale' => 'id',
                'hashing.bcrypt.rounds' => 4,
                'app.debug' => false,
                'database.default' => 'sqlite',
                'database.connections.sqlite.url' => null,
                'database.connections.sqlite.database' => $database,
                'cache.default' => 'array',
                'queue.default' => 'sync',
                'session.driver' => 'array',
                'mail.default' => 'array',
                'logging.default' => 'null',
                'kredensial.web.cookie_lokal_http' => true,
                'telegram.dev_bypass' => false,
                'telegram.bot_token' => '0:DUSK-FIKTIF',
                'telegram.bot_username' => 'sigap_dusk_bot',
                'telegram.api_base_url' => 'https://telegram.dusk.test',
            ]);
        });

        return $app;
    }

    public static function pasangBotUji(string $database): void
    {
        Http::preventStrayRequests();
        Http::fake(['https://telegram.dusk.test/*' => function (Request $request) use ($database) {
            if (preg_match('/Kode MASUK WEB SiGAP: (\d{6})/', (string) $request['text'], $hasil) === 1) {
                file_put_contents($database.'.kode', $hasil[1], LOCK_EX);
            }

            return Http::response(['ok' => true, 'result' => ['message_id' => 1]]);
        }]);
    }

    /** @return resource */
    public static function mulaiServer(string $alamat, string $database, string $appKey)
    {
        $root = dirname(__DIR__, 3);
        $env = [
            'SIGAP_DUSK_DATABASE' => $database,
            'SIGAP_DUSK_URL' => 'http://'.$alamat,
            'SIGAP_DUSK_APP_KEY' => $appKey,
        ];
        foreach (['SystemRoot', 'PATH', 'TEMP', 'TMP', 'PHPRC', 'PHP_INI_SCAN_DIR', 'LD_LIBRARY_PATH'] as $nama) {
            $nilai = getenv($nama);
            if ($nilai !== false) {
                $env[$nama] = $nilai;
            }
        }

        $server = proc_open(
            [PHP_BINARY, '-S', $alamat, '-t', $root.'/public', __DIR__.'/server.php'],
            [0 => ['pipe', 'r'], 1 => ['file', $database.'.server.log', 'a'], 2 => ['redirect', 1]],
            $pipes,
            $root,
            $env,
            ['bypass_shell' => true],
        );
        if (! is_resource($server)) {
            throw new RuntimeException('Tidak bisa memulai server PHP untuk Dusk.');
        }
        fclose($pipes[0]);

        return $server;
    }

    /** @param resource $server */
    public static function tungguServer($server, string $database): bool
    {
        $batas = microtime(true) + 8;
        do {
            if (str_contains((string) file_get_contents($database.'.server.log'), 'Development Server') && proc_get_status($server)['running']) {
                return true;
            }
            usleep(50_000);
        } while (proc_get_status($server)['running'] && microtime(true) < $batas);

        return false;
    }
}
