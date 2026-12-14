<?php

namespace Tests\Feature\Console\Terminal;

use Closure;
use Illuminate\Support\Facades\App;
use Laravel\Prompts\Key;
use Laravel\Prompts\Output\BufferedConsoleOutput;
use Laravel\Prompts\Prompt;
use PryTax\Console\Terminal\AppTerminal;
use PryTax\Console\Terminal\FormCancelled;
use PryTax\Console\Terminal\FormText;
use PryTax\Console\Terminal\TerminalApp;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalSignalsTest.
 *
 * The full-screen app's form and signals (fix 1a, item 11): during a form the tty's signal keys stay off, between the
 * prompts too, so the Ctrl+C key reaches the form as a key and cancels the form only, while a SIGINT signal ends the
 * app as SIGTERM does: the form cancelled at once, the app quitting with 130. On an `AppTerminal` whose reads are
 * scripted and whose tty modes are recorded, with the app's own signal handlers.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalSignalsTest extends TestCase
{
    use TerminalFixtures;

    /**
     * Skip without the signals' functions, which the app needs to listen for them.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        if (!function_exists('pcntl_signal') || !function_exists('posix_kill')) {
            $this->markTestSkipped('The signals need pcntl and posix.');
        }

        App::setLocale('uk');
        Prompt::interactive();
        Prompt::setOutput(new BufferedConsoleOutput);
    }

    /**
     * Test that a SIGINT signal during a form cancels it at once and ends the app with 130, as SIGTERM ends it with
     * 143; the form never reads on.
     *
     * @return void
     */
    public function testASignalDuringAFormEndsTheApp(): void
    {
        foreach ([SIGINT => 130, SIGTERM => 143, SIGHUP => 129] as $signal => $code) {
            $terminal = $this->terminal([fn () => posix_kill(getmypid(), $signal) ? '' : '', 'never read']);
            $app = $this->app($terminal);

            try {
                $app->form(fn () => (new FormText('Години'))->prompt());
                $this->fail('The form went on after the signal.');
            } catch (FormCancelled) {
                // The form is cancelled
            } finally {
                $app->restore();
            }

            $this->assertTrue($app->quitting, "signal $signal");
            $this->assertSame($code, $app->exitCode);
            $this->assertSame(['never read'], $terminal->inputs);
        }
    }

    /**
     * Test that the Ctrl+C key during a form cancels the form only (the app goes on), and that the tty's signal keys
     * and echo stay off for the whole form: before it, and again after each prompt restores the mode.
     *
     * @return void
     */
    public function testTheCtrlCKeyCancelsTheFormOnly(): void
    {
        $terminal = $this->terminal(['5', Key::ENTER, Key::CTRL_C]);
        $app = $this->app($terminal);

        try {
            $app->form(function () {
                (new FormText('Години'))->prompt();
                gc_collect_cycles();

                return (new FormText('Сума'))->prompt();
            });
            $this->fail('The form wasn\'t cancelled.');
        } catch (FormCancelled) {
            // The form is cancelled
        } finally {
            $app->restore();
        }

        $this->assertFalse($app->quitting);
        $modes = $terminal->modes;
        // Off before the form, and again once the first prompt restored the mode (the echo too: an answer to the device
        // attributes arriving between two prompts is never shown)
        $this->assertSame(['restore', 'set:-isig -echo', 'set:-icanon -isig -echo', 'restore', 'set:-isig -echo', 'set:-icanon -isig -echo'], array_slice($modes, 0, 6));
        $this->assertContains('set:-icanon -isig -echo -ixon', $modes);
    }

    /**
     * Test that while the window is too small to draw, keys do nothing but quit.
     *
     * @return void
     */
    public function testOnlyQuittingWorksWhileTooSmall(): void
    {
        Prompt::fake();
        $app = new TerminalApp($this->writingSourceFixture(), Prompt::terminal(), new BufferedOutput, 1, 'auto', false, ['TERM' => 'xterm-256color']);
        $app->overview = $this->overviewFixture();
        $app->invoiceDetails[97] = [...$this->invoiceFixture(), 'actions' => ['pdf']];
        $app->size = [50, 12];
        $app->tab = 'invoices';
        $app->screen = TerminalApp::Invoice;
        $app->invoice = 97;

        foreach (['1', '?', 'd', 'n', Key::ESCAPE, 'z'] as $key) {
            $app->handle($key);
        }

        $this->assertSame([TerminalApp::Invoice, 'invoices', null, null], [$app->screen, $app->tab, $app->question, $app->message]);
        $this->assertFalse($app->quitting);

        $app->handle('q');
        $this->assertTrue($app->quitting);
    }

    /**
     * Get an app terminal, whose reads give the inputs in turn (a closure's result, once called), and which records
     * the tty's modes set and restored instead of setting them.
     *
     * @param list<string|Closure(): string> $inputs
     *
     * @return AppTerminal&object{inputs: list<string|Closure(): string>, modes: list<string>}
     */
    private function terminal(array $inputs): AppTerminal
    {
        return new class($inputs) extends AppTerminal
        {
            /**
             * The tty's modes set (`set:…`) and restored (`restore`), in order.
             *
             * @var list<string>
             */
            public array $modes = [];

            /**
             * @param list<string|Closure(): string> $inputs
             */
            public function __construct(public array $inputs)
            {
                parent::__construct(1.0);
            }

            public function read(): string
            {
                $input = array_shift($this->inputs) ?? "\x03";

                return $input instanceof Closure ? $input() : $input;
            }

            public function setTty(string $mode): void
            {
                $this->modes[] = "set:$mode";
            }

            public function restoreTty(): void
            {
                $this->modes[] = 'restore';
            }

            public function initDimensions(): void
            {
                $this->size = [80, 24];
            }
        };
    }

    /**
     * Get an app on the terminal, listening for the signals as it does when it runs, with a way to ask a form.
     *
     * @param AppTerminal $terminal
     *
     * @return TerminalApp&object{form: Closure}
     */
    private function app(AppTerminal $terminal): TerminalApp
    {
        return new class($this->writingSourceFixture(), $terminal, new BufferedOutput) extends TerminalApp
        {
            /**
             * Ask a form as the app does, after listening for the signals and taking the terminal as it does at start.
             *
             * @param Closure $form
             *
             * @return mixed
             */
            public function form(Closure $form): mixed
            {
                $this->listen();
                $this->active = true;

                return $this->inForm($form);
            }
        };
    }
}
