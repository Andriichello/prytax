<?php

namespace Tests\Feature\Console\Terminal;

use Illuminate\Support\Facades\App;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\SessionEnded;
use PryTax\Console\Terminal\TerminalApp;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSource;
use RuntimeException;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalAppTest.
 *
 * The full-screen app driven by keys (`Prompt::fake()`): moving, a range, opening it and going back, quarters kept
 * until `r` reloads, the chart's switch, the ФОП picker, the help and quitting; the app left once its integration is
 * turned off; and the terminal restored on every way out, an exception too.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalAppTest extends TestCase
{
    use TerminalFixtures;

    /**
     * The app's output.
     *
     * @var BufferedOutput
     */
    private BufferedOutput $output;

    /**
     * Set up the test: in Ukrainian.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        App::setLocale('uk');
        $this->output = new BufferedOutput(decorated: false);
    }

    /**
     * Test that the cursor moves, `J` extends it to a range, Enter opens the range's quarters and Esc goes back.
     *
     * @return void
     */
    public function testOpensARangeOfQuartersAndGoesBack(): void
    {
        $source = $this->sourceFixture();
        $app = $this->runOn([Key::DOWN, 'J', 'K', 'K', Key::ENTER, Key::ESCAPE, 'q'], $source);
        $output = Cells::strip($this->output->fetch());

        $this->assertSame(TerminalApp::Overview, $app->screen);
        $this->assertSame(['overview:1', 'quarter:1:2026:3', 'quarter:1:2026:4'], $source->reads);
        $this->assertSame([[2026, 3], [2026, 4]], $app->opened);
        $this->assertStringContainsString('Квартали III кв. 2026 – IV кв. 2026; декларація — за IV кв. 2026', $output);
        $this->assertStringContainsString('Завантаження…', $output);
    }

    /**
     * Test that a quarter opened again isn't read again until `r` reloads (keeping the cursor), and Esc drops a range.
     *
     * @return void
     */
    public function testKeepsQuartersUntilReloaded(): void
    {
        $source = $this->sourceFixture();
        $app = $this->runOn([Key::ENTER, Key::LEFT, Key::ENTER, Key::ESCAPE, 'J', Key::ESCAPE, 'r', Key::ENTER, 'q'], $source);

        // The reload keeps the cursor on its quarter, III кв., which Enter then opens
        $this->assertSame(['overview:1', 'quarter:1:2026:4', 'overview:1', 'quarter:1:2026:3'], $source->reads);
        $this->assertSame(TerminalApp::Quarter, $app->screen);
        $this->assertNull($app->anchor);
    }

    /**
     * Test that Home, End and the page keys move to the ends, and `c` switches the panel's chart to the years.
     *
     * @return void
     */
    public function testMovesToTheEndsAndSwitchesTheChart(): void
    {
        Prompt::fake([Key::END[0], 'c', 'q']);
        Prompt::terminal()->shouldReceive('cols')->andReturn(120);
        Prompt::terminal()->shouldReceive('lines')->andReturn(40);
        $app = $this->app($this->sourceFixture(), 1);
        $app->run();

        $this->assertSame(7, $app->cursor);
        $this->assertSame('years', $app->chart);
        $this->assertStringContainsString('Дохід за роками', Cells::strip($this->output->fetch()));
    }

    /**
     * Test that with several ФОП and none named, the app opens on the picker, and `f` goes back to it.
     *
     * @return void
     */
    public function testChoosesTheFopOnThePicker(): void
    {
        $source = $this->sourceFixture(3);
        Prompt::fake([Key::DOWN, Key::ENTER, 'f', Key::DOWN, Key::ENTER, 'f', Key::ESCAPE, 'q']);
        $app = $this->app($source, null);
        $app->run();
        $output = Cells::strip($this->output->fetch());

        $this->assertStringContainsString('Виберіть ФОП', $output);
        $this->assertStringContainsString('ФОП номер 3 (закритий)', $output);
        $this->assertSame(['overview:2', 'overview:3'], $source->reads);
        $this->assertSame(3, $app->profile);
        $this->assertSame(TerminalApp::Overview, $app->screen);
    }

    /**
     * Test that `?` opens the help over the screen and Esc closes it.
     *
     * @return void
     */
    public function testShowsTheHelp(): void
    {
        $app = $this->runOn([Key::ENTER, '?', Key::ESCAPE, 'q']);

        $this->assertStringContainsString('Клавіші', Cells::strip($this->output->fetch()));
        $this->assertSame(TerminalApp::Quarter, $app->screen);
    }

    /**
     * Test that `q` and Ctrl+C quit, and the terminal is restored: the screen before, the cursor, the line wrap and
     * the tty's mode.
     *
     * @return void
     */
    public function testRestoresTheTerminalOnQuit(): void
    {
        foreach (['q', Key::CTRL_C] as $key) {
            Prompt::fake([Key::DOWN, $key]);
            Prompt::terminal()->shouldReceive('restoreTty')->once();
            $app = $this->app($this->sourceFixture(), 1);

            $this->assertSame(0, $app->run());

            $output = $this->output->fetch();

            $this->assertStringStartsWith("\e[?1049h\e[?25l\e[?7l", $output);
            $this->assertStringEndsWith("\e[0m\e[?2026l\e[?7h\e[?25h\e[?1049l", $output);
            $this->assertTrue($app->quitting);
        }
    }

    /**
     * Test that the terminal is restored when a read throws, and the exception goes on.
     *
     * @return void
     */
    public function testRestoresTheTerminalOnAnException(): void
    {
        $source = new class implements TerminalSource
        {
            public function profiles(): array
            {
                return [['id' => 1, 'full_name' => 'ФОП', 'short_name' => 'ФОП', 'is_active' => true]];
            }

            public function overview(int $profile): array
            {
                throw new RuntimeException('The database is gone.');
            }

            public function quarter(int $profile, int $year, int $quarter): array
            {
                return [];
            }
        };
        Prompt::fake([]);
        Prompt::terminal()->shouldReceive('restoreTty')->once();

        try {
            $this->app($source, 1)->run();
            $this->fail('The exception was swallowed.');
        } catch (RuntimeException $exception) {
            $this->assertSame('The database is gone.', $exception->getMessage());
        }

        $this->assertStringEndsWith("\e[?25h\e[?1049l", $this->output->fetch());
    }

    /**
     * Test that a reload, which finds the terminal's integration turned off meanwhile, ends the app: the terminal
     * restored, and the session's end passed on with its message, for the command to print; another refusal is only
     * said on the footer.
     *
     * @return void
     */
    public function testLeavesWhenTheIntegrationIsTurnedOffMeanwhile(): void
    {
        $source = new class($this) implements TerminalSource
        {
            public int $overviews = 0;

            public function __construct(protected object $test) {}

            public function profiles(): array
            {
                return [['id' => 1, 'full_name' => 'ФОП', 'short_name' => 'ФОП', 'is_active' => true]];
            }

            public function overview(int $profile): array
            {
                return match (++$this->overviews) {
                    1 => throw new TerminalException('Not now.'),
                    2 => (fn () => $this->overviewFixture())->call($this->test),
                    default => throw new SessionEnded(trans('terminal.errors.off')),
                };
            }

            public function quarter(int $profile, int $year, int $quarter): array
            {
                return [];
            }
        };
        Prompt::fake(['r', 'r']);
        Prompt::terminal()->shouldReceive('restoreTty')->once();
        $app = $this->app($source, 1);

        try {
            $app->run();
            $this->fail('The app went on after the terminal was turned off.');
        } catch (SessionEnded $ended) {
            $this->assertSame(trans('terminal.errors.off'), $ended->getMessage());
        }

        $output = $this->output->fetch();
        $this->assertSame(3, $source->overviews);
        $this->assertStringContainsString('Not now.', Cells::strip($output));
        $this->assertStringEndsWith("\e[?25h\e[?1049l", $output);
    }

    /**
     * Run the app on the keys, on the fixed source's first ФОП, at 80×24.
     *
     * @param list<string> $keys
     * @param TerminalSource|null $source
     *
     * @return TerminalApp
     */
    private function runOn(array $keys, ?TerminalSource $source = null): TerminalApp
    {
        Prompt::fake($keys);
        $app = $this->app($source ?? $this->sourceFixture(), 1);
        $app->run();

        return $app;
    }

    /**
     * Get the app on the source, on the faked terminal.
     *
     * @param TerminalSource $source
     * @param int|null $profile
     *
     * @return TerminalApp
     */
    private function app(TerminalSource $source, ?int $profile): TerminalApp
    {
        return new TerminalApp($source, Prompt::terminal(), $this->output, $profile, 'auto', false, ['TERM' => 'xterm-256color']);
    }
}
