<?php

namespace Tests\Feature\Rbac;

use App\Enums\RelawanUnit;
use App\Enums\Role;
use App\Models\AiDraft;
use App\Models\Armada;
use App\Models\AuditLog;
use App\Models\BahanBaku;
use App\Models\BuktiDistribusi;
use App\Models\FeedbackKeluhan;
use App\Models\Invitation;
use App\Models\JadwalDistribusi;
use App\Models\JadwalProduksi;
use App\Models\Lampiran;
use App\Models\LogProduksi;
use App\Models\Menu;
use App\Models\NotifikasiPerjalanan;
use App\Models\Pemasok;
use App\Models\PembelianBahan;
use App\Models\PemeriksaanMutu;
use App\Models\PencairanDana;
use App\Models\PenerimaManfaat;
use App\Models\PengajuanMenu;
use App\Models\Pengeluaran;
use App\Models\Pengemudi;
use App\Models\PermintaanResetPassword;
use App\Models\RekapHarian;
use App\Models\StandarGizi;
use App\Models\TitikLayanan;
use App\Models\User;
use App\Support\Rbac;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Routing\Middleware\ThrottleRequests;
use Illuminate\Routing\Route;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Route as RouteFacade;
use Illuminate\Support\Str;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\CreatesSppg;
use Tests\TestCase;

/**
 * Sapuan otomatis seluruh rute api/v1/* untuk semua peran non-investor terhadap matriks config/rbac.php (F-08 / #167).
 */
class NonInvestorRouteSweepTest extends TestCase
{
    use CreatesSppg, RefreshDatabase;

    protected int $sppgA;

    protected int $sppgB;

    protected User $kepalaA;

    protected User $rekanA;

    /** @var array<string, string|int> */
    protected array $params = [];

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(ThrottleRequests::class);

        config([
            'telegram.bot_token' => '123456:test-token-sweep',
            'telegram.miniapp_url' => 'https://example.test/app',
        ]);

        Http::fake([
            'api.telegram.org/*' => Http::response(['ok' => true, 'result' => ['message_id' => 1]]),
        ]);

        $this->sppgA = $this->createSppg('SPPG A');
        $this->sppgB = $this->createSppg('SPPG B');

        $this->kepalaA = User::factory()->role(Role::KepalaSppg)->create(['sppg_id' => $this->sppgA]);
        $this->rekanA = User::factory()->role(Role::StafGudang)->create(['sppg_id' => $this->sppgA]);

        $titik = TitikLayanan::factory()->create(['sppg_id' => $this->sppgA]);
        $penerima = PenerimaManfaat::factory()->create(['sppg_id' => $this->sppgA, 'titik_layanan_id' => $titik->id]);
        $bahan = BahanBaku::factory()->create(['sppg_id' => $this->sppgA]);
        $pemasok = Pemasok::factory()->create(['sppg_id' => $this->sppgA]);
        $standarGizi = StandarGizi::factory()->create(['sppg_id' => $this->sppgA]);
        $menu = Menu::factory()->create(['sppg_id' => $this->sppgA]);
        $jadwalProduksi = JadwalProduksi::factory()->create([
            'sppg_id' => $this->sppgA,
            'menu_id' => $menu->id,
            'dibuat_oleh' => $this->kepalaA->id,
        ]);
        $armada = Armada::factory()->create(['sppg_id' => $this->sppgA]);
        $pengemudi = Pengemudi::factory()->create(['sppg_id' => $this->sppgA]);
        $jadwalDistribusi = JadwalDistribusi::factory()->create([
            'sppg_id' => $this->sppgA,
            'jadwal_produksi_id' => $jadwalProduksi->id,
            'titik_layanan_id' => $titik->id,
            'armada_id' => $armada->id,
            'pengemudi_id' => $pengemudi->id,
        ]);
        $logProduksi = LogProduksi::factory()->create([
            'sppg_id' => $this->sppgA,
            'jadwal_produksi_id' => $jadwalProduksi->id,
            'dicatat_oleh' => $this->kepalaA->id,
        ]);
        $mutu = PemeriksaanMutu::factory()->create([
            'sppg_id' => $this->sppgA,
            'jadwal_produksi_id' => $jadwalProduksi->id,
        ]);
        $bukti = BuktiDistribusi::factory()->create([
            'sppg_id' => $this->sppgA,
            'jadwal_distribusi_id' => $jadwalDistribusi->id,
            'dicatat_oleh' => $this->kepalaA->id,
        ]);
        $notifikasi = NotifikasiPerjalanan::factory()->create([
            'sppg_id' => $this->sppgA,
            'jadwal_distribusi_id' => $jadwalDistribusi->id,
            'titik_layanan_id' => $titik->id,
            'dipicu_oleh' => $this->kepalaA->id,
        ]);
        $pencairan = PencairanDana::factory()->create(['sppg_id' => $this->sppgA]);
        $pengeluaran = Pengeluaran::factory()->create(['sppg_id' => $this->sppgA]);
        $keluhan = FeedbackKeluhan::factory()->create([
            'sppg_id' => $this->sppgA,
            'titik_layanan_id' => $titik->id,
            'dicatat_oleh' => $this->kepalaA->id,
        ]);
        $lampiran = Lampiran::factory()->create([
            'sppg_id' => $this->sppgA,
            'lampiranable_type' => $pengeluaran->getMorphClass(),
            'lampiranable_id' => $pengeluaran->id,
            'uploaded_by' => $this->kepalaA->id,
        ]);
        $rekap = RekapHarian::factory()->create(['sppg_id' => $this->sppgA]);
        $pengajuanMenu = PengajuanMenu::factory()->create([
            'sppg_id' => $this->sppgA,
            'menu_id' => $menu->id,
        ]);
        $pembelian = PembelianBahan::factory()->create([
            'sppg_id' => $this->sppgA,
            'bahan_baku_id' => $bahan->id,
            'pemasok_id' => $pemasok->id,
            'dicatat_oleh' => $this->rekanA->id,
        ]);
        $invitation = Invitation::factory()->create([
            'sppg_id' => $this->sppgA,
            'created_by' => $this->kepalaA->id,
        ]);
        $permintaanReset = PermintaanResetPassword::query()->forceCreate([
            'id' => (string) Str::ulid(),
            'user_id' => $this->rekanA->id,
            'sppg_id' => $this->sppgA,
            'status' => 'menunggu',
            'kedaluwarsa_pada' => now()->addHour(),
        ]);
        $auditLog = AuditLog::factory()->create(['user_id' => $this->kepalaA->id]);
        $aiDraft = AiDraft::factory()->create([
            'user_id' => $this->kepalaA->id,
            'sppg_id' => $this->sppgA,
        ]);
        $sesiToken = $this->rekanA->createToken('uji-sesi');

        $this->params = [
            'armada' => $armada->id,
            'pengemudi' => $pengemudi->id,
            'id' => $auditLog->id,
            'bahan_baku' => $bahan->id,
            'buktiDistribusi' => $bukti->id,
            'jadwal_distribusi' => $jadwalDistribusi->id,
            'jadwal' => $jadwalProduksi->id,
            'keluhan' => $keluhan->id,
            'pencairanDana' => $pencairan->id,
            'pengeluaran' => $pengeluaran->id,
            'lampiran' => $lampiran->id,
            'log_produksi' => $logProduksi->id,
            'standar_gizi' => $standarGizi->id,
            'menu' => $menu->id,
            'pemeriksaan_mutu' => $mutu->id,
            'notifikasiPerjalanan' => $notifikasi->id,
            'pemasok' => $pemasok->id,
            'pembelian_bahan' => $pembelian->id,
            'penerimaManfaat' => $penerima->id,
            'invitation' => $invitation->id,
            'permintaan' => $permintaanReset->id,
            'user' => $this->rekanA->id,
            'sesi' => $sesiToken->accessToken->id,
            'sppg' => $this->sppgA,
            'titikLayanan' => $titik->id,
            'pengajuan' => $pengajuanMenu->id,
            'rekapHarian' => $rekap->id,
            'uuid' => $aiDraft->uuid,
        ];
    }

    /** @return array<string, array{Role, ?RelawanUnit}> */
    public static function peranNonInvestorProvider(): array
    {
        return [
            'admin' => [Role::Admin, null],
            'kepala_sppg' => [Role::KepalaSppg, null],
            'ahli_gizi' => [Role::AhliGizi, null],
            'akuntan' => [Role::Akuntan, null],
            'staf_gudang' => [Role::StafGudang, null],
            'relawan_dapur' => [Role::Relawan, RelawanUnit::Dapur],
            'relawan_distribusi' => [Role::Relawan, RelawanUnit::Distribusi],
            'relawan_tanpa_unit' => [Role::Relawan, null],
        ];
    }

    public function test_peta_sapuan_mencakup_seluruh_rute_api_v1(): void
    {
        $admin = User::factory()->admin()->create();
        $ruteTeruji = 0;

        foreach ($this->ruteApiV1Terproteksi() as $route) {
            $name = (string) $route->getName();
            $this->assertNotSame('', $name, 'Rute tanpa nama ditemukan: '.$route->uri());

            foreach ($this->metodeRute($route) as $method) {
                $hasil = $this->diizinkan($admin, $name, $method);
                $this->assertIsBool($hasil, "Rute {$method} {$name} ({$route->uri()}) belum dipetakan di NonInvestorRouteSweepTest.");
                $ruteTeruji++;
            }
        }

        $this->assertGreaterThan(150, $ruteTeruji);
    }

    #[DataProvider('peranNonInvestorProvider')]
    public function test_sapu_seluruh_rute_api_v1_per_peran_non_investor(Role $role, ?RelawanUnit $unit): void
    {
        $actor = User::factory()->role($role, $unit)->create([
            'sppg_id' => $role === Role::Admin ? null : $this->sppgA,
        ]);

        $this->app['auth']->forgetGuards();
        $this->masukPenuh($actor);

        // Urutkan GET terlebih dahulu, lalu tulis non-DELETE, dan DELETE paling akhir agar fixture tidak terhapus sebelum diuji.
        $daftarUji = [];

        foreach ($this->ruteApiV1Terproteksi() as $route) {
            $name = (string) $route->getName();
            $uri = '/'.$this->isiParameterUri($route->uri());

            foreach ($this->metodeRute($route) as $method) {
                $prioritas = match ($method) {
                    'GET' => 1,
                    'DELETE' => 3,
                    default => 2,
                };

                $daftarUji[] = [
                    'prioritas' => $prioritas,
                    'method' => $method,
                    'name' => $name,
                    'uri' => $uri,
                    'allowed' => $this->diizinkan($actor, $name, $method),
                ];
            }
        }

        usort($daftarUji, static fn (array $a, array $b): int => $a['prioritas'] <=> $b['prioritas']);

        foreach ($daftarUji as $item) {
            if ($item['name'] === 'api.v1.lampiran.store') {
                $response = $this->withHeaders(['Accept' => 'application/json'])->post($item['uri'], [
                    'modul' => 'keluhan',
                    'sppg_id' => $this->sppgA,
                    'berkas' => UploadedFile::fake()->image('uji-sweep.jpg', 100, 100),
                ]);
            } else {
                $response = $this->json($item['method'], $item['uri'], []);
            }

            $status = $response->status();
            $label = sprintf('[%s%s] %s %s (%s)', $role->value, $unit ? ':'.$unit->value : '', $item['method'], $item['uri'], $item['name']);

            if ($item['allowed'] === false) {
                $expectedDenied = match (true) {
                    str_starts_with($item['name'], 'api.v1.ai-drafts.') => [403, 404], $item['name'] === 'api.v1.pengguna.show' => [404], default => [403]
                };
                $this->assertContains($status, $expectedDenied, "{$label} seharusnya ditolak (".implode('/', $expectedDenied)."), tetapi mendapat {$status}.");
            } else {
                $this->assertNotContains($status, [403, 500], "{$label} seharusnya diizinkan melewati otorisasi, tetapi mendapat {$status}.");
            }
        }
    }

    public function test_pengecualian_r_bintang_profil_sendiri_dan_kepemilikan_relawan(): void
    {
        // 1. Peran bertanda R* pada modul pengguna boleh membaca profil dirinya sendiri (200), meski ditolak pada profil rekan (403).
        foreach ([Role::AhliGizi, Role::Akuntan, Role::StafGudang, Role::Relawan] as $role) {
            $user = User::factory()->role($role, $role === Role::Relawan ? RelawanUnit::Dapur : null)->create([
                'sppg_id' => $this->sppgA,
            ]);

            $this->app['auth']->forgetGuards();
            $this->masukPenuh($user);

            $this->getJson("/api/v1/pengguna/{$user->id}")->assertOk();
            $this->getJson("/api/v1/pengguna/{$this->rekanA->id}")->assertNotFound();
        }

        // 2. Relawan unit dapur boleh mengubah log produksi miliknya sendiri pada hari yang sama, dan ditolak keesokan harinya.
        $relawanDapur = User::factory()->role(Role::Relawan, RelawanUnit::Dapur)->create(['sppg_id' => $this->sppgA]);
        $jadwal = JadwalProduksi::factory()->create(['sppg_id' => $this->sppgA]);
        $logSendiri = LogProduksi::factory()->create([
            'sppg_id' => $this->sppgA,
            'jadwal_produksi_id' => $jadwal->id,
            'dicatat_oleh' => $relawanDapur->id,
        ]);
        $keluhanSendiri = FeedbackKeluhan::factory()->create([
            'sppg_id' => $this->sppgA,
            'dicatat_oleh' => $relawanDapur->id,
        ]);

        $this->app['auth']->forgetGuards();
        $this->masukPenuh($relawanDapur);

        $this->getJson("/api/v1/keluhan/{$keluhanSendiri->id}")->assertOk();

        $statusHariSama = $this->patchJson("/api/v1/log-produksi/{$logSendiri->id}", [])->status();
        $this->assertNotContains($statusHariSama, [403, 500]);

        $this->travel(1)->days();
        $this->patchJson("/api/v1/log-produksi/{$logSendiri->id}", [])->assertForbidden();

        // 3. Relawan unit distribusi boleh membaca bukti distribusi yang dicatatnya sendiri (200).
        $relawanDistribusi = User::factory()->role(Role::Relawan, RelawanUnit::Distribusi)->create(['sppg_id' => $this->sppgA]);
        $jadwalDist = JadwalDistribusi::factory()->create(['sppg_id' => $this->sppgA]);
        $buktiSendiri = BuktiDistribusi::factory()->create([
            'sppg_id' => $this->sppgA,
            'jadwal_distribusi_id' => $jadwalDist->id,
            'dicatat_oleh' => $relawanDistribusi->id,
        ]);

        $this->app['auth']->forgetGuards();
        $this->masukPenuh($relawanDistribusi);

        $this->getJson("/api/v1/bukti-distribusi/{$buktiSendiri->id}")->assertOk();
    }

    /** @return list<Route> */
    private function ruteApiV1Terproteksi(): array
    {
        $hasil = [];

        foreach (RouteFacade::getRoutes()->getRoutes() as $route) {
            /** @var Route $route */
            if (! str_starts_with($route->uri(), 'api/v1/')) {
                continue;
            }

            $name = (string) $route->getName();

            if (
                str_starts_with($name, 'api.v1.auth.')
                || str_starts_with($name, 'api.v1.web.auth.')
                || $name === 'api.v1.telegram.webhook'
                || str_contains($route->uri(), 'telegram')
                || str_starts_with($route->uri(), 'api/v1/_uji')
            ) {
                continue;
            }

            $hasil[] = $route;
        }

        return $hasil;
    }

    /** @return list<string> */
    private function metodeRute(Route $route): array
    {
        $methods = array_values(array_diff($route->methods(), ['HEAD']));

        // Laravel mendaftarkan PUT dan PATCH pada satu Route; uji PATCH sebagai representasi pembaruan.
        if (in_array('PUT', $methods, true) && in_array('PATCH', $methods, true)) {
            $methods = array_values(array_diff($methods, ['PUT']));
        }

        return $methods;
    }

    private function isiParameterUri(string $uri): string
    {
        return (string) preg_replace_callback('/\{([^}?]+)\??\}/', function (array $m) use ($uri): string {
            $key = $m[1];
            $this->assertArrayHasKey($key, $this->params, "Parameter URI {{$key}} pada {$uri} belum memiliki fixture.");

            return (string) $this->params[$key];
        }, $uri);
    }

    /**
     * Peta otorisasi sumber kebenaran dari config/rbac.php & Policy untuk setiap rute api/v1/*.
     *
     * @return bool|null null jika rute belum dipetakan (akan menggagalkan test_peta_sapuan_mencakup_seluruh_rute_api_v1).
     */
    private function diizinkan(User $user, string $name, string $method): ?bool
    {
        $crud = static fn (string $modul): bool => match ($method) {
            'GET' => Rbac::can($user, $modul, 'R'),
            'POST' => Rbac::can($user, $modul, 'C'),
            'PUT', 'PATCH' => Rbac::can($user, $modul, 'U'),
            'DELETE' => Rbac::can($user, $modul, 'D'),
            default => false,
        };

        // Rute lintas peran (scope per akun/SPPG aktif).
        if ($name === 'api.v1.sppg-saya' || $name === 'api.v1.ai-drafts.index') {
            return true;
        }

        if (in_array($name, ['api.v1.ai-drafts.show', 'api.v1.ai-drafts.destroy'], true)) {
            // Fixture ai_drafts dibuat atas nama kepalaA; hanya pemilik draf yang boleh mengakses.
            return $user->id === $this->kepalaA->id;
        }

        if ($name === 'api.v1.dashboard') {
            return $user->canAuthenticate() && ($user->isAdmin() || $user->sppg_id !== null);
        }

        // Audit log khusus Admin.
        if (str_starts_with($name, 'api.v1.audit-log.')) {
            return $user->isAdmin();
        }

        // Armada & Pengemudi (modul: armada).
        if (str_starts_with($name, 'api.v1.armada.') || str_starts_with($name, 'api.v1.pengemudi.')) {
            return $crud('armada');
        }

        // Bahan Baku & Mutasi Stok (modul: bahan-baku + aksi lihat-mutasi-stok).
        if ($name === 'api.v1.bahan-baku.mutasi.index') {
            return Rbac::can($user, 'bahan-baku', 'R') && Rbac::canAction($user, 'lihat-mutasi-stok');
        }

        if ($name === 'api.v1.bahan-baku.mutasi.store') {
            return Rbac::can($user, 'bahan-baku', 'U');
        }

        if (str_starts_with($name, 'api.v1.bahan-baku.')) {
            return $crud('bahan-baku');
        }

        // Bukti Distribusi (modul: bukti-distribusi; relawan hanya unit distribusi & catatan/tugas sendiri).
        if ($name === 'api.v1.bukti-distribusi.show') {
            if ($user->role === Role::Relawan) {
                return false; // Fixture dicatat oleh kepalaA.
            }

            return $crud('bukti-distribusi');
        }

        if (str_starts_with($name, 'api.v1.bukti-distribusi.')) {
            if ($user->role === Role::Relawan && in_array($method, ['PUT', 'PATCH'], true)) {
                return false; // Fixture dimiliki kepalaA (bukan milik relawan sendiri).
            }

            return $crud('bukti-distribusi');
        }

        // Jadwal Produksi & Distribusi (modul: jadwal + unit_rules jenis + own_same_day).
        if ($name === 'api.v1.jadwal.produksi-ringkas') {
            return Rbac::can($user, 'jadwal', 'R');
        }

        if (str_starts_with($name, 'api.v1.distribusi.')) {
            if ($user->role === Role::Relawan && in_array($method, ['PUT', 'PATCH'], true)) {
                return false; // Fixture dimiliki kepalaA.
            }

            return match ($method) {
                'GET' => Rbac::canForJenis($user, 'jadwal', 'R', 'distribusi'),
                'POST' => Rbac::canForJenis($user, 'jadwal', 'C', 'distribusi'),
                'PUT', 'PATCH' => Rbac::canForJenis($user, 'jadwal', 'U', 'distribusi'),
                'DELETE' => Rbac::canForJenis($user, 'jadwal', 'D', 'distribusi'),
                default => false,
            };
        }

        if (str_starts_with($name, 'api.v1.jadwal.')) {
            if ($user->role === Role::Relawan && in_array($method, ['PUT', 'PATCH'], true)) {
                return false; // Fixture dimiliki kepalaA.
            }

            return match ($method) {
                'GET' => Rbac::canForJenis($user, 'jadwal', 'R', 'produksi'),
                'POST' => Rbac::canForJenis($user, 'jadwal', 'C', 'produksi'),
                'PUT', 'PATCH' => Rbac::canForJenis($user, 'jadwal', 'U', 'produksi'),
                'DELETE' => Rbac::canForJenis($user, 'jadwal', 'D', 'produksi'),
                default => false,
            };
        }

        // Keluhan (modul: keluhan; relawan hanya membaca keluhan yang dicatatnya sendiri).
        if ($name === 'api.v1.keluhan.show') {
            if ($user->role === Role::Relawan) {
                return false; // Fixture dicatat oleh kepalaA.
            }

            return $crud('keluhan');
        }

        if (str_starts_with($name, 'api.v1.keluhan.')) {
            return $crud('keluhan');
        }

        // Keuangan: Pencairan Dana & Pengeluaran (modul: keuangan + keputusan pengeluaran).
        if ($name === 'api.v1.keuangan.pengeluaran.keputusan') {
            return Rbac::canDecide($user, 'keuangan');
        }

        if (str_starts_with($name, 'api.v1.keuangan.')) {
            return $crud('keuangan');
        }

        // Lampiran: show terikat induk Pengeluaran, store tertunda untuk modul keluhan.
        if ($name === 'api.v1.lampiran.show') {
            return Rbac::can($user, 'keuangan', 'R');
        }

        if ($name === 'api.v1.lampiran.store') {
            return Rbac::can($user, 'keluhan', 'C') || Rbac::can($user, 'keluhan', 'U');
        }

        // Laporan BGN (modul: keuangan + aksi lihat-laporan-bgn).
        if (str_starts_with($name, 'api.v1.laporan-bgn.')) {
            return Rbac::can($user, 'keuangan', 'R') && Rbac::canAction($user, 'lihat-laporan-bgn');
        }

        // Log Produksi (modul: log-produksi; relawan hanya dapur, U hanya own_same_day).
        if (str_starts_with($name, 'api.v1.log-produksi.')) {
            if ($user->role === Role::Relawan && in_array($method, ['PUT', 'PATCH'], true)) {
                return false; // Fixture dimiliki kepalaA.
            }

            return $crud('log-produksi');
        }

        // Menu & Standar Gizi (modul: menu-gizi + persetujuan-menu untuk ajukan).
        if ($name === 'api.v1.menu-gizi.ajukan') {
            return Rbac::can($user, 'persetujuan-menu', 'C');
        }

        if ($name === 'api.v1.menu-gizi.rincian-biaya') {
            return Rbac::can($user, 'menu-gizi', 'R')
                && (Rbac::can($user, 'persetujuan-menu', 'R') || Rbac::can($user, 'pemasok', 'R'));
        }

        if (str_starts_with($name, 'api.v1.menu-gizi.') || str_starts_with($name, 'api.v1.standar-gizi.')) {
            return $crud('menu-gizi');
        }

        // Pemeriksaan Mutu (modul: mutu).
        if (str_starts_with($name, 'api.v1.mutu.')) {
            return $crud('mutu');
        }

        // Notifikasi Perjalanan (modul: notifikasi-perjalanan; relawan hanya unit distribusi & record milik sendiri).
        if (in_array($name, ['api.v1.notifikasi-perjalanan.show', 'api.v1.notifikasi-perjalanan.status'], true)) {
            if ($user->role === Role::Relawan) {
                return false; // Fixture dipicu oleh kepalaA.
            }

            return $crud('notifikasi-perjalanan');
        }

        if (str_starts_with($name, 'api.v1.notifikasi-perjalanan.')) {
            return $crud('notifikasi-perjalanan');
        }

        // Pemasok & Riwayat Harga (modul: pemasok).
        if (str_starts_with($name, 'api.v1.pemasok.')) {
            return $crud('pemasok');
        }

        // Pembelian Bahan & Verifikasi Akuntan (modul: pembelian-bahan + keputusan).
        if ($name === 'api.v1.pembelian-bahan.verifikasi') {
            return Rbac::canDecide($user, 'pembelian-bahan');
        }

        if (str_starts_with($name, 'api.v1.pembelian-bahan.')) {
            return $crud('pembelian-bahan');
        }

        // Penerima Manfaat & Agregat (modul: penerima-manfaat).
        if ($name === 'api.v1.penerima-manfaat.agregat') {
            return Rbac::canAggregate($user, 'penerima-manfaat');
        }

        if (str_starts_with($name, 'api.v1.penerima-manfaat.')) {
            return $crud('penerima-manfaat');
        }

        // Pengguna, Undangan, Permintaan Reset, Sesi, Kepemilikan SPPG (modul: pengguna).
        if (str_starts_with($name, 'api.v1.pengguna.undangan.')) {
            return Rbac::can($user, 'pengguna', 'C');
        }

        if (
            str_starts_with($name, 'api.v1.pengguna.permintaan-reset.')
            || str_starts_with($name, 'api.v1.pengguna.sesi.')
            || str_starts_with($name, 'api.v1.pengguna.kepemilikan-sppg.')
            || $name === 'api.v1.pengguna.reset-password'
        ) {
            return Rbac::can($user, 'pengguna', 'U');
        }

        if ($name === 'api.v1.pengguna.show') {
            // Fixture {user} adalah rekanA; peran R* tidak boleh melihat profil pengguna lain.
            return Rbac::can($user, 'pengguna', 'R') && ! Rbac::isSelfOnly($user, 'pengguna', 'R');
        }

        if (str_starts_with($name, 'api.v1.pengguna.')) {
            return $crud('pengguna');
        }

        // Persetujuan Menu (modul: persetujuan-menu + keputusan).
        if ($name === 'api.v1.persetujuan-menu.keputusan') {
            return Rbac::canDecide($user, 'persetujuan-menu');
        }

        if (str_starts_with($name, 'api.v1.persetujuan-menu.')) {
            return $crud('persetujuan-menu');
        }

        // Rekap Harian (modul: rekap-harian).
        if (str_starts_with($name, 'api.v1.rekap-harian.')) {
            return $crud('rekap-harian');
        }

        // Data SPPG & Saldo Awal (modul: sppg).
        if ($name === 'api.v1.sppg.saldo-awal') {
            return in_array($user->role, [Role::Admin, Role::Akuntan], true);
        }

        if (str_starts_with($name, 'api.v1.sppg.')) {
            return $crud('sppg');
        }

        // Titik Layanan & Undangan PIC (modul: titik-layanan).
        if ($name === 'api.v1.titik-layanan.undangan-pic') {
            return Rbac::can($user, 'titik-layanan', 'U');
        }

        if (str_starts_with($name, 'api.v1.titik-layanan.')) {
            return $crud('titik-layanan');
        }

        return null;
    }
}
