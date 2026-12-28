<?php

namespace Tests\Unit;

use Facebook\WebDriver\Remote\RemoteWebDriver;
use Facebook\WebDriver\Remote\RemoteWebElement;
use Illuminate\Config\Repository;
use Illuminate\Container\Container;
use Laravel\Dusk\Browser;
use Laravel\Dusk\Component;
use Laravel\Dusk\Page;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tests\DemoBrowser;
use Tests\DuskTestCase;

class DuskDemoTest extends TestCase
{
    private Container $previousContainer;

    protected function setUp(): void
    {
        parent::setUp();
        $this->previousContainer = Container::getInstance();
        $container = new Container;
        $container->instance('config', new Repository(['dusk' => ['demo' => true, 'demo_delay_ms' => 800]]));
        Container::setInstance($container);
        RecordingDemoBrowser::$events = [];
    }

    protected function tearDown(): void
    {
        Container::setInstance($this->previousContainer);
        parent::tearDown();
    }

    #[TestWith([null, null, false, 800])]
    #[TestWith(['0', '1500', false, 1500])]
    #[TestWith(['1', null, true, 800])]
    #[TestWith(['true', '1200', true, 1200])]
    #[TestWith(['1', '-20', true, 0])]
    public function test_environment_controls_demo_and_nonnegative_delay(?string $demo, ?string $delay, bool $enabled, int $milliseconds): void
    {
        $variables = ['DUSK_DEMO' => $demo, 'DUSK_DEMO_DELAY_MS' => $delay];
        $original = [];
        foreach ($variables as $key => $value) {
            $original[$key] = [getenv($key), $_ENV[$key] ?? null, $_SERVER[$key] ?? null];
            unset($_ENV[$key], $_SERVER[$key]);
            putenv($value === null ? $key : $key.'='.$value);
        }

        try {
            $settings = require dirname(__DIR__, 2).'/config/dusk.php';

            $this->assertSame($enabled, $settings['demo']);
            $this->assertSame($milliseconds, $settings['demo_delay_ms']);
        } finally {
            foreach ($original as $key => [$value, $env, $server]) {
                putenv($value === false ? $key : $key.'='.$value);
                if ($env !== null) {
                    $_ENV[$key] = $env;
                }
                if ($server !== null) {
                    $_SERVER[$key] = $server;
                }
            }
        }
    }

    public function test_chained_page_and_component_actions_pause_before_submitting(): void
    {
        $element = $this->createMock(RemoteWebElement::class);
        $element->method('clear')->willReturnSelf();
        $element->method('sendKeys')->willReturnCallback(function (mixed $value) use ($element): RemoteWebElement {
            RecordingDemoBrowser::$events[] = $value;

            return $element;
        });
        $element->method('click')->willReturnCallback(function () use ($element): RemoteWebElement {
            RecordingDemoBrowser::$events[] = 'submit';

            return $element;
        });
        $driver = $this->createMock(RemoteWebDriver::class);
        $driver->method('findElement')->willReturn($element);
        $driver->method('findElements')->willReturn([$element]);
        $browser = new RecordingDemoBrowser($driver);
        $page = new class extends Page
        {
            public function url(): string
            {
                return '/';
            }

            public function fillName(Browser $browser): void
            {
                $browser->type('#name', 'Kevin');
            }
        };
        $component = new class extends Component
        {
            public function selector(): string
            {
                return 'form';
            }
        };

        $browser->on($page)->fillName()->within($component, function (Browser $form): void {
            $form->type('#department', 'HSE')->click('button');
        });

        $this->assertSame([800, 'Kevin', 800, 'HSE', 800, 'submit'], RecordingDemoBrowser::$events);
    }

    public function test_demo_pause_uses_custom_delay_and_does_nothing_when_disabled(): void
    {
        $browser = new RecordingDemoBrowser($this->createStub(RemoteWebDriver::class));
        config(['dusk.demo_delay_ms' => 1200]);
        $browser->demoPause();
        config(['dusk.demo' => false]);
        $browser->demoPause();

        $this->assertSame([1200], RecordingDemoBrowser::$events);
    }

    public function test_runner_uses_original_browser_normally_and_holds_all_demo_browsers_before_closing_secondary(): void
    {
        $runner = new class('test_placeholder') extends DuskTestCase
        {
            public function test_placeholder(): void {}

            public function browserFor(RemoteWebDriver $driver): Browser
            {
                return $this->newBrowser($driver);
            }

            public function finishBrowsers(Browser ...$browsers): void
            {
                $this->closeAllButPrimary(collect($browsers));
            }
        };
        $driver = $this->createStub(RemoteWebDriver::class);
        $this->assertInstanceOf(DemoBrowser::class, $runner->browserFor($driver));
        config(['dusk.demo' => false]);
        $this->assertSame(Browser::class, $runner->browserFor($driver)::class);
        config(['dusk.demo' => true]);
        $primary = $this->createMock(Browser::class);
        $primary->expects($this->once())->method('pause')->with(800);
        $primary->expects($this->never())->method('quit');
        $secondary = $this->createMock(Browser::class);
        $events = [];
        $secondary->expects($this->once())->method('pause')->with(800)->willReturnCallback(function () use (&$events): void {
            $events[] = 'pause';
        });
        $secondary->expects($this->once())->method('quit')->willReturnCallback(function () use (&$events): void {
            $events[] = 'quit';
        });

        $runner->finishBrowsers($primary, $secondary);

        $this->assertSame(['pause', 'quit'], $events);
    }
}

class RecordingDemoBrowser extends DemoBrowser
{
    /** @var list<int|string> */
    public static array $events = [];

    public function pause(mixed $milliseconds): static
    {
        self::$events[] = $milliseconds;

        return $this;
    }
}
