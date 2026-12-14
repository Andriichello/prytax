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
 * until `r` reloads, the chart's switch, the ФОП picker, the help and quitting; the invoices' tab, its filter, an
 * invoice and back, each tab keeping its screen, the tab kept across the picker; where the app is written down and
 * restored, and opened on an invoice or a quarter; the app left once its integration is turned off; and the terminal
 * restored on every way out, an exception too.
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

            public function invoices(int $profile): array
            {
                return [];
            }

            public function invoice(int $profile, int $invoice): array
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

            public function invoices(int $profile): array
            {
                return [];
            }

            public function invoice(int $profile, int $invoice): array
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
     * Test that `2` shows the invoices (read once), the cursor moves, Tab switches the filter keeping the invoice, Enter
     * opens it, Esc goes back to the list and `1` back to the overview.
     *
     * @return void
     */
    public function testShowsTheInvoicesOnTheSecondTab(): void
    {
        $source = $this->sourceFixture();
        $app = $this->runOn(['2', Key::DOWN, Key::TAB, Key::ENTER, Key::ESCAPE, '1', 'q'], $source);
        $output = Cells::strip($this->output->fetch());

        $this->assertSame(['overview:1', 'invoices:1', 'invoice:1:99'], $source->reads);
        $this->assertSame([TerminalApp::Overview, 'overview'], [$app->screen, $app->tab]);
        $this->assertSame(['unpaid', 99], [$app->filter, $app->invoice]);
        $this->assertStringContainsString('KS-2026-10-15-7 · ● готовий · прострочено з 19.10.2026', $output);
        $this->assertStringContainsString('Неоплачені 4', $output);
    }

    /**
     * Test that each tab keeps its screen (a quarter, an invoice) when the other is shown, and `r` reads again what
     * the screen shows: the overview, the invoices and the invoice.
     *
     * @return void
     */
    public function testKeepsEachTabsScreenAndReloadsIt(): void
    {
        $source = $this->sourceFixture();
        $app = $this->runOn([Key::ENTER, '2', Key::ENTER, '1', '2', 'r', 'q'], $source);

        $this->assertSame(['overview:1', 'quarter:1:2026:4', 'invoices:1', 'invoice:1:100', 'overview:1', 'invoices:1', 'invoice:1:100'], $source->reads);
        $this->assertSame(TerminalApp::Invoice, $app->screen);
        $this->assertSame(['overview' => TerminalApp::Quarter, 'invoices' => TerminalApp::Invoice], $app->tabScreens);
    }

    /**
     * Test that Backspace doesn't leave an invoice (it is left for deleting a draft), while Esc, ← and h do; and the
     * tabs' keys do nothing on the help.
     *
     * @return void
     */
    public function testLeavesAnInvoiceOnlyByItsBackKeys(): void
    {
        $app = $this->runOn(['2', Key::ENTER, Key::BACKSPACE, Key::DELETE, '?', '1', Key::ESCAPE, 'q']);

        $this->assertSame([TerminalApp::Invoice, 'invoices'], [$app->screen, $app->tab]);

        foreach ([Key::ESCAPE, Key::LEFT, 'h'] as $key) {
            $this->assertSame(TerminalApp::Invoices, $this->runOn(['2', Key::ENTER, $key, 'q'])->screen);
        }
    }

    /**
     * Test that the tab is kept across the ФОП picker: another ФОП opens on the invoices, which are read for it.
     *
     * @return void
     */
    public function testKeepsTheTabAcrossThePicker(): void
    {
        $source = $this->sourceFixture(3);
        Prompt::fake(['2', 'f', Key::ESCAPE, 'f', Key::DOWN, Key::ENTER, 'q']);
        $app = $this->app($source, 1);
        $app->run();

        $this->assertSame(['overview:1', 'invoices:1', 'overview:2', 'invoices:2'], $source->reads);
        $this->assertSame([TerminalApp::Invoices, 'invoices', 2], [$app->screen, $app->tab, $app->profile]);
    }

    /**
     * Test that where the app is, written down and given to a new app, brings it back to the same tab, screens,
     * quarters, range, filter, invoice and scrolls.
     *
     * @return void
     */
    public function testComesBackToTheSamePlace(): void
    {
        $first = $this->runOn([Key::DOWN, 'J', Key::ENTER, 'c', Key::LEFT, '2', Key::TAB, Key::DOWN, Key::ENTER, Key::DOWN, 'q']);
        $place = json_decode(json_encode($first->place(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR);

        Prompt::fake(['q']);
        $source = $this->sourceFixture();
        $second = new TerminalApp($source, Prompt::terminal(), $this->output, 1, 'auto', false, ['TERM' => 'xterm-256color'], $place);
        $second->run();

        $this->assertSame($first->place(), $second->place());
        $this->assertSame([TerminalApp::Invoice, 'unpaid', 2, 1], [$second->screen, $second->filter, $second->cursor, $second->anchor]);
        $this->assertSame(['overview:1', 'invoices:1', 'invoice:1:' . $first->invoice], $source->reads);
    }

    /**
     * Test that the app opens on an invoice named by its number (any case), showing every status where its filter
     * wouldn't; an unknown one is said on the footer over the list.
     *
     * @return void
     */
    public function testOpensAnInvoiceByItsNumber(): void
    {
        Prompt::fake(['q']);
        $source = $this->sourceFixture();
        $app = new TerminalApp($source, Prompt::terminal(), $this->output, 1, 'auto', false, [], ['screen' => TerminalApp::Invoice, 'seek' => 'ls-2026-10-15-11', 'filter' => 'drafts']);
        $app->run();

        $this->assertSame(['overview:1', 'invoices:1', 'invoice:1:97'], $source->reads);
        $this->assertSame([TerminalApp::Invoice, 'all', 97], [$app->screen, $app->filter, $app->invoice]);

        Prompt::fake(['q']);
        $app = new TerminalApp($this->sourceFixture(), Prompt::terminal(), $this->output, 1, 'auto', false, [], ['screen' => TerminalApp::Invoice, 'seek' => 'XX-1']);
        $this->output->fetch();
        $app->run();

        $this->assertSame(TerminalApp::Invoices, $app->screen);
        $this->assertStringContainsString('Немає інвойсу «XX-1».', Cells::strip($this->output->fetch()));
    }

    /**
     * Test that a place given before a ФОП is chosen opens the first one chosen on the picker there.
     *
     * @return void
     */
    public function testOpensTheFirstFopChosenOnThePlace(): void
    {
        $source = $this->sourceFixture(3);
        Prompt::fake([Key::ENTER, 'q']);
        $app = new TerminalApp($source, Prompt::terminal(), $this->output, null, 'auto', false, [], ['screen' => TerminalApp::Quarter, 'opened' => [[2026, 2]], 'quarter' => [2026, 2]]);
        $app->run();

        $this->assertSame(['overview:1', 'quarter:1:2026:2'], $source->reads);
        $this->assertSame([TerminalApp::Quarter, 2], [$app->screen, $app->cursor]);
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
