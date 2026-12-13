<?php

use Illuminate\Contracts\Http\Kernel;
use Illuminate\Http\Request;
use Tests\Browser\Support\LingkunganDusk;

// Router-only untuk PHP development server yang dibuat tes Dusk.
if (PHP_SAPI !== 'cli-server' || $_SERVER['REMOTE_ADDR'] !== '127.0.0.1') {
    http_response_code(404);

    return true;
}

$database = getenv('SIGAP_DUSK_DATABASE');
$url = getenv('SIGAP_DUSK_URL');
$appKey = getenv('SIGAP_DUSK_APP_KEY');
if (! $database || ! is_file($database) || ! $url || ! $appKey) {
    http_response_code(503);

    return true;
}

$root = dirname(__DIR__, 3);
$path = parse_url($_SERVER['REQUEST_URI'], PHP_URL_PATH);
if (is_string($path) && preg_match('#^/web/assets/[A-Za-z0-9_.-]+\.(?:js|css|svg|png|webp|woff2)$#D', $path) && is_file($root.'/public'.$path)) {
    return false;
}

if ($path === '/' || $path === '/web/' || $path === '/web/index.html') {
    header('Content-Type: text/html; charset=UTF-8');
    readfile($root.'/public/web/index.html');

    return true;
}

require $root.'/vendor/autoload.php';
$app = LingkunganDusk::buatAplikasi($database, $url, $appKey);
$request = Request::capture();
$app->instance('request', $request);
$kernel = $app->make(Kernel::class);
$kernel->bootstrap();
LingkunganDusk::pasangBotUji($database);
$app->handleRequest($request);

return true;
