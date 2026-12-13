<?php

namespace Tests\Browser\Support;

use Laravel\Dusk\Chrome\ChromeProcess;
use RuntimeException;
use Symfony\Component\Process\Process;

final class PenggerakChrome
{
    private static ?Process $proses = null;

    private static string $url;

    public static function alamat(): string
    {
        if (self::$proses?->isRunning()) {
            return self::$url;
        }

        $alamat = LingkunganDusk::alamatLokal();
        $port = substr(strrchr($alamat, ':'), 1);
        $binary = getenv('SIGAP_DUSK_CHROMEDRIVER');
        $proses = (new ChromeProcess(is_string($binary) && $binary !== '' ? $binary : null))
            ->toProcess(['--port='.$port]);
        $proses->start();

        $url = 'http://'.$alamat;
        $batas = microtime(true) + 12;
        $http = stream_context_create(['http' => ['timeout' => 0.5]]);
        do {
            $status = @file_get_contents($url.'/status', false, $http);
            if ($status !== false && (json_decode($status, true)['value']['ready'] ?? false)) {
                self::$proses = $proses;
                self::$url = $url;
                register_shutdown_function(static fn () => $proses->stop());

                return $url;
            }
            usleep(100_000);
        } while ($proses->isRunning() && microtime(true) < $batas);

        $keluaran = trim($proses->getOutput()."\n".$proses->getErrorOutput());
        $proses->stop();
        throw new RuntimeException('ChromeDriver gagal siap untuk Dusk. '.$keluaran);
    }
}
