<?php

namespace Tests;

use Closure;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Application;
use Illuminate\Support\Collection;
use Laravel\Dusk\Browser;
use Laravel\Dusk\TestCase as BaseTestCase;
use PHPUnit\Framework\Attributes\BeforeClass;
use RuntimeException;
use Tests\Browser\Pbi23SapCalculationBrowserTest;
use Tests\Browser\Pbi24KonversiPoinSapBrowserTest;

abstract class DuskTestCase extends BaseTestCase
{
    /** @var resource|null */
    private static $managedServer = null;

    private int $demoStartedAt;

    /** @var list<string> */
    protected array $additionalBrowserArguments = [];

    /** @var array<string, mixed> */
    protected array $additionalBrowserPreferences = [];

    /**
     * Prepare for Dusk test execution.
     */
    #[BeforeClass]
    public static function prepare(): void
    {
        if (static::runningInSail()) {
            return;
        }

        static::ensureIsolatedDuskRuntime();

        $driverUrl = getenv('DUSK_DRIVER_URL');
        $duskEnvPath = __DIR__.'/../.env.dusk';

        if (($driverUrl === false || $driverUrl === '') && file_exists($duskEnvPath)) {
            $duskEnvContent = file_get_contents($duskEnvPath);
            if ($duskEnvContent !== false && preg_match('/^DUSK_DRIVER_URL=(.+)$/m', $duskEnvContent, $matches) === 1) {
                $driverUrl = trim($matches[1], " \t\n\r\0\x0B\"'");
            }
        }

        $effectiveUrl = ($driverUrl !== false && $driverUrl !== '') ? $driverUrl : 'http://127.0.0.1:9515';
        $host = parse_url($effectiveUrl, PHP_URL_HOST) ?: '127.0.0.1';
        $port = (int) (parse_url($effectiveUrl, PHP_URL_PORT) ?: 9515);

        if ($port === 9515 && in_array($host, ['127.0.0.1', 'localhost'], true)) {
            $socket = @fsockopen($host, $port, $errno, $errstr, 0.2);
            if ($socket !== false) {
                fclose($socket);

                return;
            }

            static::startChromeDriver(['--port=9515']);
        }
    }

    /**
     * Saat dijalankan langsung lewat `php artisan dusk` tanpa scripts/test-xampp.zsh,
     * siapkan prefix tabel sementara & server HTTP lokal terisolasi secara otomatis.
     */
    private static function ensureIsolatedDuskRuntime(): void
    {
        $existingPrefix = getenv('XAMPP_TEST_TABLE_PREFIX');
        if ($existingPrefix !== false && $existingPrefix !== '') {
            return;
        }

        $duskEnvPath = __DIR__.'/../.env.dusk';
        if (! file_exists($duskEnvPath)) {
            return;
        }

        $prefix = 'dusk_'.bin2hex(random_bytes(6)).'_';
        $socket = @stream_socket_server('tcp://127.0.0.1:0');
        if ($socket === false) {
            throw new RuntimeException('Gagal mengalokasikan port lokal untuk server Dusk.');
        }

        $socketName = stream_socket_get_name($socket, false);
        fclose($socket);
        $port = explode(':', (string) $socketName)[1] ?? '8019';
        $appUrl = "http://127.0.0.1:{$port}";

        $duskEnv = static::parseEnvFile($duskEnvPath);
        $caseSeconds = getenv('DUSK_CASE_SECONDS');
        if ($caseSeconds === false || $caseSeconds === '') {
            $caseSeconds = $duskEnv['DUSK_CASE_SECONDS'] ?? '30';
        }

        $runtimeEnv = [
            'APP_ENV' => 'testing',
            'APP_DEBUG' => 'false',
            'APP_KEY' => $duskEnv['APP_KEY'] ?? 'base64:'.base64_encode(random_bytes(32)),
            'APP_URL' => $appUrl,
            'DB_CONNECTION' => 'mysql',
            'DB_HOST' => $duskEnv['DB_HOST'] ?? '127.0.0.1',
            'DB_PORT' => $duskEnv['DB_PORT'] ?? '3306',
            'DB_DATABASE' => $duskEnv['DB_DATABASE'] ?? 'safetrack_dusk',
            'DB_USERNAME' => $duskEnv['DB_USERNAME'] ?? 'root',
            'DB_PASSWORD' => $duskEnv['DB_PASSWORD'] ?? '',
            'DB_URL' => '',
            'DB_SOCKET' => '',
            'XAMPP_TEST_TABLE_PREFIX' => $prefix,
            'SESSION_DRIVER' => 'database',
            'SESSION_COOKIE' => 'dusk_'.getmypid(),
            'CACHE_STORE' => 'file',
            'CACHE_PREFIX' => 'dusk_'.getmypid(),
            'QUEUE_CONNECTION' => 'sync',
            'MAIL_MAILER' => 'array',
            'BCRYPT_ROUNDS' => '4',
            'DUSK_CASE_SECONDS' => (string) $caseSeconds,
            'DUSK_HEADLESS' => getenv('DUSK_HEADLESS') !== false ? (string) getenv('DUSK_HEADLESS') : ($duskEnv['DUSK_HEADLESS'] ?? 'false'),
            'DUSK_BROWSER' => $duskEnv['DUSK_BROWSER'] ?? 'chrome',
            'DUSK_DRIVER_URL' => $duskEnv['DUSK_DRIVER_URL'] ?? 'http://127.0.0.1:9515',
        ];

        foreach ($runtimeEnv as $key => $value) {
            putenv("{$key}={$value}");
            $_ENV[$key] = $value;
            $_SERVER[$key] = $value;
        }

        $publicDir = realpath(__DIR__.'/../public');
        $serverScript = realpath(__DIR__.'/../vendor/laravel/framework/src/Illuminate/Foundation/resources/server.php');
        if (in_array(static::class, [Pbi23SapCalculationBrowserTest::class, Pbi24KonversiPoinSapBrowserTest::class], true)) {
            $serverScript = realpath(__DIR__.'/../scripts/pbi23-dusk-server.php');
            $runtimeEnv['SESSION_EXPIRE_ON_CLOSE'] = 'true';
        }
        if ($publicDir === false || $serverScript === false) {
            throw new RuntimeException('Direktori public atau server.php Laravel tidak ditemukan.');
        }

        $procEnv = array_filter(
            array_merge(getenv() ?: [], $_ENV, $runtimeEnv),
            static fn (mixed $value): bool => is_string($value)
        );
        $nullDevice = PHP_OS_FAMILY === 'Windows' ? 'NUL' : '/dev/null';
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['file', $nullDevice, 'w'],
            2 => ['file', $nullDevice, 'w'],
        ];

        $command = [PHP_BINARY, '-S', "127.0.0.1:{$port}", $serverScript];
        $process = proc_open($command, $descriptors, $pipes, $publicDir, $procEnv);
        if (! is_resource($process)) {
            throw new RuntimeException('Gagal menyalakan server HTTP lokal untuk Dusk.');
        }

        if (isset($pipes[0]) && is_resource($pipes[0])) {
            fclose($pipes[0]);
        }

        static::$managedServer = $process;
        register_shutdown_function(static function (): void {
            if (is_resource(static::$managedServer)) {
                proc_terminate(static::$managedServer);
                proc_close(static::$managedServer);
                static::$managedServer = null;
            }
        });

        for ($attempt = 0; $attempt < 50; $attempt++) {
            $check = @fsockopen('127.0.0.1', (int) $port, $errno, $errstr, 0.2);
            if ($check !== false) {
                fclose($check);

                return;
            }
            usleep(100_000);
        }

        throw new RuntimeException("Server HTTP lokal Dusk di {$appUrl} tidak merespons.");
    }

    /**
     * @return array<string, string>
     */
    private static function parseEnvFile(string $path): array
    {
        $values = [];
        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        if ($lines === false) {
            return $values;
        }

        foreach ($lines as $line) {
            $trimmed = trim($line);
            if ($trimmed === '' || str_starts_with($trimmed, '#') || ! str_contains($trimmed, '=')) {
                continue;
            }
            [$key, $val] = explode('=', $trimmed, 2);
            $values[trim($key)] = trim($val, " \t\n\r\0\x0B\"'");
        }

        return $values;
    }

    public function createApplication(): Application
    {
        $app = require __DIR__.'/../bootstrap/app.php';
        $hasDuskEnv = file_exists(__DIR__.'/../.env.dusk');

        if ($hasDuskEnv) {
            $app->loadEnvironmentFrom('.env.dusk');
        }
        $app->make(Kernel::class)->bootstrap();

        if ($hasDuskEnv && (
            ! $app->environment('testing')
            || $app['config']->get('database.default') !== 'mysql'
            || $app['config']->get('database.connections.mysql.database') !== 'safetrack_dusk'
            || filled($app['config']->get('database.connections.mysql.url'))
        )) {
            throw new RuntimeException('Dusk hanya boleh memakai MySQL safetrack_dusk dengan APP_ENV=testing. Jalankan php scripts/test-pbi.php.');
        }

        if ($hasDuskEnv) {
            $app->bind(Blueprint::class,
                static fn (Application $application, array $parameters): Blueprint => new class($parameters['connection'], $parameters['table'], $parameters['callback'] ?? null) extends Blueprint
                {
                    /** @param list<string> $columns */
                    protected function createIndexName(mixed $type, array $columns): string
                    {
                        $indexName = parent::createIndexName($type, $columns);

                        return strlen($indexName) <= 64
                            ? $indexName
                            : substr($indexName, 0, 47).'_'.substr(hash('sha256', $indexName), 0, 16);
                    }
                }
            );
        }

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();
        $artifactsPath = config('dusk.artifacts', 'storage/app/dusk-artifacts');
        $directory = base_path($artifactsPath);
        foreach (['screenshots', 'console', 'source'] as $type) {
            if (! is_dir($directory.'/'.$type)) {
                mkdir($directory.'/'.$type, 0755, true);
            }
        }
        Browser::$storeScreenshotsAt = $directory.'/screenshots';
        Browser::$storeConsoleLogAt = $directory.'/console';
        Browser::$storeSourceAt = $directory.'/source';
        Browser::$waitSeconds = 10;
    }

    /** Sisakan waktu membaca hasil setelah interaksi terakhir selama demo. */
    public function browse(Closure $callback, ?int $finalPauseMs = null): void
    {
        $this->demoStartedAt = hrtime(true);
        parent::browse($callback);
        $target = $this->demoMilliseconds(100);
        if ($target === 0 && $finalPauseMs === null) {
            return;
        }

        $remaining = $target - intdiv(hrtime(true) - $this->demoStartedAt, 1_000_000);
        static::$browsers->first()->pause($finalPauseMs ?? max($remaining, $this->demoMilliseconds(5)));

        $duration = intdiv(hrtime(true) - $this->demoStartedAt, 1_000_000);
        $directory = base_path(config('dusk.artifacts'));
        file_put_contents($directory.'/timings.tsv', $this->nameWithDataSet()."\t".$duration.PHP_EOL, FILE_APPEND | LOCK_EX);
    }

    protected function demoMilliseconds(int $percent): int
    {
        return (int) getenv('DUSK_CASE_SECONDS') * 10 * $percent;
    }

    protected function tearDown(): void
    {
        if (file_exists(__DIR__.'/../.env.dusk')) {
            static::closeAll();
        }
        parent::tearDown();
    }

    protected function newBrowser(mixed $driver): Browser
    {
        return config('dusk.demo') ? new DemoBrowser($driver) : parent::newBrowser($driver);
    }

    protected function closeAllButPrimary(mixed $browsers): Collection
    {
        foreach ($browsers as $browser) {
            $this->demoPause($browser);
        }

        return parent::closeAllButPrimary($browsers);
    }

    protected function demoPause(Browser $browser): void
    {
        if (config('dusk.demo')) {
            $browser->pause((int) config('dusk.demo_delay_ms', 800));
        }
    }

    protected function driver(): RemoteWebDriver
    {
        $usingCustomDuskEnv = file_exists(__DIR__.'/../.env.dusk');

        $arguments = [
            '--start-maximized',
            '--window-size=1440,1000',
            '--disable-search-engine-choice-screen',
            '--disable-smooth-scrolling',
            '--disable-gpu',
            '--no-sandbox',
            ...$this->additionalBrowserArguments,
        ];

        $runHeadless = $usingCustomDuskEnv
            ? (bool) config('dusk.headless', true)
            : filter_var($_ENV['DUSK_HEADLESS'] ?? env('DUSK_HEADLESS', false), FILTER_VALIDATE_BOOL);

        if ($runHeadless && ! config('dusk.demo')) {
            $arguments[] = '--headless=new';
        }

        $edge = ! config('dusk.demo') && $usingCustomDuskEnv && config('dusk.browser') === 'edge';
        $capabilities = $edge ? DesiredCapabilities::microsoftEdge() : DesiredCapabilities::chrome();
        $browserOptions = ['args' => $arguments];
        if ($this->additionalBrowserPreferences !== []) {
            $browserOptions['prefs'] = $this->additionalBrowserPreferences;
        }
        $capabilities->setCapability($edge ? 'ms:edgeOptions' : 'goog:chromeOptions', $browserOptions);
        $capabilities->setCapability('pageLoadStrategy', 'eager');

        $driverUrl = $usingCustomDuskEnv
            ? config('dusk.driver_url', 'http://127.0.0.1:4445')
            : ($_ENV['DUSK_DRIVER_URL'] ?? env('DUSK_DRIVER_URL', 'http://localhost:9515'));

        $driver = RemoteWebDriver::create($driverUrl, $capabilities, 120000, 180000);

        $artifactsPath = config('dusk.artifacts', 'storage/app/dusk-artifacts');
        if ($artifactsPath) {
            $dir = base_path($artifactsPath);
            if (! is_dir($dir)) {
                mkdir($dir, 0755, true);
            }
            file_put_contents(
                $dir.'/browser-capabilities.json',
                json_encode($driver->getCapabilities()->toArray(), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)
            );
        }

        $this->demoStartedAt = hrtime(true);

        return $driver;
    }

    protected function evidence(Browser $browser, string $step = 'result'): void
    {
        $filename = preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->nameWithDataSet()).'-'.$step;
        $browser->screenshot($filename)->storeSource($filename);
    }
}
