<?php

namespace Tests;

use Closure;
use Facebook\WebDriver\Remote\DesiredCapabilities;
use Facebook\WebDriver\Remote\RemoteWebDriver;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Laravel\Dusk\Browser;
use Laravel\Dusk\TestCase as BaseTestCase;
use PHPUnit\Framework\Attributes\BeforeClass;
use RuntimeException;

abstract class DuskTestCase extends BaseTestCase
{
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
            throw new RuntimeException('Dusk hanya boleh memakai MySQL safetrack_dusk dengan APP_ENV=testing. Jalankan php scripts/test-pbi9.php.');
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
    public function browse(Closure $callback): void
    {
        $start = hrtime(true);
        parent::browse($callback);
        $target = $this->demoMilliseconds(100);
        if ($target === 0) {
            return;
        }

        $remaining = $target - intdiv(hrtime(true) - $start, 1_000_000);
        if ($remaining > 0) {
            static::$browsers->first()->pause($remaining);
        }

        $duration = intdiv(hrtime(true) - $start, 1_000_000);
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

        if ($runHeadless) {
            $arguments[] = '--headless=new';
        }

        $edge = $usingCustomDuskEnv && config('dusk.browser') === 'edge';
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

        return $driver;
    }

    protected function evidence(Browser $browser, string $step = 'result'): void
    {
        $filename = preg_replace('/[^A-Za-z0-9_-]+/', '-', $this->nameWithDataSet()).'-'.$step;
        $browser->screenshot($filename)->storeSource($filename);
    }
}
