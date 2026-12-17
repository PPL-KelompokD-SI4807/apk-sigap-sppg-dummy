<?php

namespace Tests\Browser\Support;

use App\Enums\Role;
use App\Models\Sppg;
use App\Models\User;
use Facebook\WebDriver\Chrome\ChromeOptions;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Laravel\Dusk\Browser;
use Laravel\Dusk\TestCase;

abstract class KasusDusk extends TestCase
{
    use BantuanDusk;

    protected const PENGGUNA = 'operator.dusk';

    protected const SANDI = 'SandiDusk123';

    protected const NAMA = 'Operator Dusk Fiktif';

    protected const INPUT_KODE = '.login input[name="kode"]';

    protected Sppg $sppg;

    protected User $operator;

    private string $database;

    private string $url;

    private string $appKey;

    /** @var resource|null */
    private $server = null;

    public function createApplication(): Application
    {
        $app = LingkunganDusk::buatAplikasi($this->database, $this->url, $this->appKey);
        $app->make(Kernel::class)->bootstrap();

        return $app;
    }

    protected function driver(): RemoteWebDriver
    {
        $chrome = (new ChromeOptions)->addArguments(['--headless=new', '--window-size=1280,900']);

        $binary = getenv('SIGAP_DUSK_CHROME_BINARY');
        if (is_string($binary) && $binary !== '') {
            $chrome->setBinary($binary);
        }

        if (PHP_OS_FAMILY === 'Linux' && getenv('SIGAP_DUSK_ISOLATED_CLOUD') === '1') {
            // Dedicated cloud runner: the app and ChromeDriver remain on loopback.
            $chrome->addArguments([
                '--no-sandbox',
                '--disable-dev-shm-usage',
                '--disable-breakpad',
                '--disable-crash-reporter',
                '--remote-debugging-pipe',
                '--no-proxy-server',
                '--host-resolver-rules=MAP * ~NOTFOUND, EXCLUDE localhost, EXCLUDE 127.0.0.1',
            ]);
        }

        return RemoteWebDriver::create(
            PenggerakChrome::alamat(),
            DesiredCapabilities::chrome()->setCapability(ChromeOptions::CAPABILITY, $chrome),
        );
    }

    protected function setUp(): void
    {
        self::assertFileExists(dirname(__DIR__, 3).'/public/web/index.html', 'Jalankan npm run build sebelum mulai Dusk.');
        $alamat = LingkunganDusk::alamatLokal();
        $database = tempnam(sys_get_temp_dir(), 'sigap-dusk-');
        self::assertIsString($database, 'Tidak bisa membuat basis data SQLite sementara.');
        $this->database = $database;
        $this->url = 'http://'.$alamat;
        $this->appKey = 'base64:'.base64_encode(random_bytes(32));

        parent::setUp();

        // Setiap skenario memakai database, kunci aplikasi, dan origin lokal sendiri.
        $artefak = storage_path('framework/testing/dusk');
        if (! is_dir($artefak)) {
            mkdir($artefak, 0777, true);
        }
        Browser::$storeScreenshotsAt = Browser::$storeConsoleLogAt = Browser::$storeSourceAt = $artefak;

        self::assertSame(0, Artisan::call('migrate', ['--force' => true]), 'Migrasi SQLite Dusk gagal.');
        $this->sppg = Sppg::factory()->create(['nama' => 'SPPG Uji Dusk']);
        $peran = $this->peran();
        $this->operator = User::factory()
            ->role($peran)
            ->state(['sppg_id' => $peran->tanpaSppgId() ? null : $this->sppg->id])
            ->denganKredensial(self::PENGGUNA, self::SANDI)
            ->create(['name' => self::NAMA]);

        $this->server = LingkunganDusk::mulaiServer($alamat, $this->database, $this->appKey);
        self::assertTrue(LingkunganDusk::tungguServer($this->server, $this->database), 'Server Dusk gagal berjalan.');
    }

    protected function tearDown(): void
    {
        try {
            if (is_resource($this->server)) {
                proc_terminate($this->server);
                proc_close($this->server);
            }
            if ($this->app !== null) {
                DB::purge('sqlite');
            }
            parent::tearDown();
        } finally {
            if (isset($this->database)) {
                foreach (['', '.kode', '.server.log', '-wal', '-shm'] as $akhiran) {
                    $path = $this->database.$akhiran;
                    if (is_file($path)) {
                        unlink($path);
                    }
                }
            }
        }
    }

    protected function peran(): Role
    {
        return Role::KepalaSppg;
    }

    protected function mintaKode(Browser $browser): string
    {
        $browser->visit('/')
            ->waitFor('.login form')
            ->type('identitas', self::PENGGUNA)
            ->type('password', self::SANDI)
            ->press('Masuk')
            ->waitFor(self::INPUT_KODE);

        $kotakMasuk = $this->database.'.kode';
        $browser->waitUsing(5, 100, fn () => is_file($kotakMasuk) && strlen((string) file_get_contents($kotakMasuk)) === 6, 'Bot fiktif belum menerima kode.');
        $kode = file_get_contents($kotakMasuk);
        self::assertIsString($kode);
        self::assertMatchesRegularExpression('/^\d{6}$/', $kode);

        return $kode;
    }

    protected function masuk(Browser $browser): void
    {
        $kode = $this->mintaKode($browser);
        $browser->type('kode', $kode)
            ->press('Verifikasi')
            ->waitForText(self::NAMA);
    }

    protected function buka(Browser $browser, string $rute): Browser
    {
        return $browser->visit('/#'.$rute);
    }

    protected function bukaDetailKartu(Browser $browser, string $rute, int $id, string $teks): Browser
    {
        $tautan = '.cards a[href="#'.$rute.'/'.$id.'"]';

        return $this->buka($browser, $rute)
            ->waitFor($tautan)
            ->assertSeeIn($tautan, $teks)
            ->click($tautan)
            ->waitFor('.detail');
    }
}
