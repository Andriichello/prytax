<?php

namespace Tests\Feature\Console\Terminal;

use Core\Models\User;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Storage;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use PryTax\Console\Commands\Terminal;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\SessionSource;
use PryTax\Console\Terminal\TerminalApp;
use PryTax\Console\Terminal\TerminalFiles;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Models\Account;
use PryTax\Models\Integration;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use PryTax\Services\Invoices\InvoiceWriter;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalPdfTest.
 *
 * `d` on an invoice in the full-screen app (R5), through the fake terminal on the app's own API and database, in a
 * temporary folder: without the launcher the PDF the API gives lands in the folder the app runs in, said with its full
 * path, with or without changes allowed; with the launcher's handover the app writes it and its place into the run's
 * outbox, restores the terminal and ends with exit code 75, and `--resume` comes back to the same invoice saying what
 * the launcher saved; a draft says to freeze it first; `--resume` without a state starts as usual.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalPdfTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * The ФОП.
     *
     * @var Profile
     */
    private Profile $profile;

    /**
     * Its owner, whom the terminal acts as.
     *
     * @var User
     */
    private User $owner;

    /**
     * Its USD account.
     *
     * @var Account
     */
    private Account $account;

    /**
     * The app's output.
     *
     * @var BufferedOutput
     */
    private BufferedOutput $output;

    /**
     * The temporary folder, with `here/` (the folder the app runs in) and `storage/` (the terminal's own).
     *
     * @var string
     */
    private string $folder;

    /**
     * Set up the test: a ФОП with a USD account, on 5 December 2026, in Ukrainian, and the temporary folder.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('api-core.files.disk'));
        $this->travelTo('2026-12-05 10:00:00');
        App::setLocale('uk');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $this->owner = $this->userOf($this->profile->organization);
        $this->account = $this->createAccount($this->profile);
        $this->output = new BufferedOutput(decorated: false);
        $this->folder = sys_get_temp_dir() . '/prytax-terminal-pdf-' . bin2hex(random_bytes(6));
        mkdir("$this->folder/here", 0777, true);
        mkdir("$this->folder/storage", 0777, true);
    }

    /**
     * Tear down the test: the temporary folder removed.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->folder);

        parent::tearDown();
    }

    /**
     * Test that, without the launcher, `d` on a frozen invoice saves the API's PDF under its own name into the folder
     * the app runs in, never over a file, and says its full path on the footer; without changes allowed too.
     *
     * @return void
     */
    public function testSavesThePdfIntoTheFolderItRunsIn(): void
    {
        $invoice = $this->createFrozenInvoice($this->profile, $this->account)->load('primaryFile');
        $name = $invoice->primaryFile->name;
        file_put_contents("$this->folder/here/$name", 'mine');
        $saved = "$this->folder/here/" . TerminalFiles::numbered($name, 2);

        $footer = $this->footerAfter(['2', Key::ENTER, 'd'], $this->files([]), writes: false);

        $this->assertSame('mine', file_get_contents("$this->folder/here/$name"));
        $this->assertSame($invoice->primaryFile->contents(), file_get_contents($saved));
        $this->assertStringContainsString('Збережено: ', $footer);
        $this->assertStringContainsString(basename($this->folder), $footer);
        $this->assertDirectoryDoesNotExist("$this->folder/storage/outbox");
    }

    /**
     * Test that the saved file's path, the only place the person learns where it went, is never cut on the footer: at
     * 60 columns it wraps onto the footer's lines, broken at its `/`; and that where the folder the app runs in can't
     * be written, the footer says that this is why it is saved elsewhere.
     *
     * @return void
     */
    public function testSaysTheWholePathAndWhyItSavedElsewhere(): void
    {
        $invoice = $this->createFrozenInvoice($this->profile, $this->account)->load('primaryFile');
        $deep = "$this->folder/here/" . implode('/', array_fill(0, 6, 'a-rather-long-folder-name'));
        mkdir($deep, 0777, true);
        $app = $this->app(new TerminalFiles([], $deep, "$this->folder/storage"));
        $app->size = [60, 15];
        $app->notice = trans('terminal.pdf.saved', ['path' => "$deep/{$invoice->primaryFile->name}"]);
        $frame = array_map(fn (string $line) => Cells::strip($line), $app->frame());
        $footer = implode('', array_map(fn (string $line) => trim(ltrim(trim($line), '●')), array_slice($frame, -8)));

        $this->assertCount(15, $frame);
        $this->assertStringContainsString("Збережено:$deep/{$invoice->primaryFile->name}", str_replace(' ', '', $footer));
        $this->assertStringNotContainsString('…', implode("\n", $frame));

        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestIncomplete('Root writes into any folder: the fallback is not checked.');
        }

        chmod("$this->folder/here", 0555);

        try {
            $footer = $this->footerAfter(['2', Key::ENTER, 'd'], $this->files([]), writes: false);
        } finally {
            chmod("$this->folder/here", 0777);
        }

        $this->assertStringContainsString("Тека, з якої запущено ($this->folder/here), недоступна для запису, тож збережено: $this->folder/storage/saved/", $footer);
    }

    /**
     * Test that, with the launcher's handover, `d` writes the PDF and the app's place into the run's outbox, restores
     * the terminal and ends with exit code 75; and that `--resume` then opens the same invoice of the same ФОП, says
     * on the footer what the launcher saved, and deletes the state.
     *
     * @return void
     */
    public function testHandsOverToTheLauncherAndComesBack(): void
    {
        $this->createFrozenInvoice($this->profile, $this->account);
        $invoice = $this->createFrozenInvoice($this->profile, $this->account)->load('primaryFile');
        $env = ['PRYTAX_TERMINAL_HANDOVER' => '1', 'PRYTAX_TERMINAL_RUN' => '1764940000-4242-17'];
        Prompt::fake(['2', Key::DOWN, Key::UP, Key::ENTER, 'd']);
        $app = $this->app($this->files($env));

        $code = $app->run();
        $outbox = "$this->folder/storage/outbox/1764940000-4242-17";

        $this->assertSame(TerminalFiles::HANDOVER, $code);
        $this->assertSame([$invoice->primaryFile->name], array_values(array_diff(scandir($outbox), ['.', '..'])));
        $this->assertSame($invoice->primaryFile->contents(), file_get_contents("$outbox/{$invoice->primaryFile->name}"));
        $this->assertStringEndsWith("\e[?1049l", $this->output->fetch());
        $state = json_decode(file_get_contents("$outbox.resume.json"), true);
        $this->assertSame([TerminalApp::Invoice, 'invoices', $invoice->id, $this->profile->id], [$state['screen'], $state['tab'], $state['invoice'], $state['profile']]);

        $files = $this->files([...$env, 'PRYTAX_TERMINAL_SAVED' => "./{$invoice->primaryFile->name}"]);
        [$place, $profile, $notice] = Terminal::resumed($files, true, ['screen' => TerminalApp::Overview], [$this->profile->id]);
        Prompt::fake([]);
        $resumed = $this->app($files, $place, $profile);
        $resumed->notice = $notice;
        $footer = $this->footerOf($resumed, []);

        $this->assertFileDoesNotExist("$outbox.resume.json");
        $this->assertSame([TerminalApp::Invoice, $invoice->id], [$resumed->screen, $resumed->invoice]);
        $this->assertStringContainsString("Збережено: ./{$invoice->primaryFile->name}", $footer);
    }

    /**
     * Test that a file the launcher couldn't put into the folder `./start` was run from (it hands back the temporary
     * folder's path instead of `./name`) is said on the footer with why it is there; one saved there as saved.
     *
     * @return void
     */
    public function testSaysAFileLeftInATemporaryFolderAndWhy(): void
    {
        $files = $this->files(['PRYTAX_TERMINAL_HANDOVER' => '1', 'PRYTAX_TERMINAL_RUN' => 'run-1', 'PRYTAX_TERMINAL_SAVED' => "/tmp/prytax-terminal.Ab12/Invoice 7.pdf\n./Invoice 8.pdf"]);
        [, , $notice] = Terminal::resumed($files, true, [], [$this->profile->id]);

        $this->assertSame('Збережено: ./Invoice 8.pdf Теку, з якої запущено ./start, не вдалося записати: файл у тимчасовій теці: /tmp/prytax-terminal.Ab12/Invoice 7.pdf', $notice);
        $this->assertSame('Збережено: ./Invoice 8.pdf', Terminal::savedNotice(['./Invoice 8.pdf']));
        $this->assertNull(Terminal::savedNotice([]));
    }

    /**
     * Test that `--resume` without a state (or with the ФОП no longer seen) starts where `--open` says, as usual.
     *
     * @return void
     */
    public function testResumesWithoutAStateAsUsual(): void
    {
        $files = $this->files(['PRYTAX_TERMINAL_HANDOVER' => '1', 'PRYTAX_TERMINAL_RUN' => 'run-1']);

        $this->assertSame([['screen' => TerminalApp::Invoices], null, null], Terminal::resumed($files, true, ['screen' => TerminalApp::Invoices], [$this->profile->id]));

        $files->keepResume(['screen' => TerminalApp::Invoice, 'invoice' => 7, 'profile' => 999]);
        $this->assertSame([[], null, null], Terminal::resumed($files, true, [], [$this->profile->id]));
        $this->assertNull($files->takeResume());
    }

    /**
     * Test that `d` on a draft says to freeze it first, and writes nothing, the launcher's handover or not.
     *
     * @return void
     */
    public function testSaysToFreezeADraftFirst(): void
    {
        [$client, $contract] = $this->createClientWithContract($this->profile);
        $this->inProfile($this->profile, fn () => app(InvoiceWriter::class)->create($this->profile, [
            'client_id' => $client->id,
            'contract_id' => $contract->id,
            'receiving_account_id' => $this->account->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'items' => [['quantity' => '10']],
        ]));
        $files = $this->files(['PRYTAX_TERMINAL_HANDOVER' => '1', 'PRYTAX_TERMINAL_RUN' => 'run-1']);

        $footer = $this->footerAfter(['2', Key::ENTER, 'd'], $files);

        $this->assertStringContainsString(trans('terminal.pdf.draft'), $footer);
        $this->assertSame(['.', '..'], scandir("$this->folder/here"));
        $this->assertDirectoryDoesNotExist("$this->folder/storage/outbox");
        $this->assertSame(1, Invoice::query()->withoutGlobalScopes()->count());
    }

    /**
     * Get the files of a run in the environment, in `here/`, with `storage/` as the terminal's folder.
     *
     * @param array<string, string> $env
     *
     * @return TerminalFiles
     */
    private function files(array $env): TerminalFiles
    {
        return new TerminalFiles($env, "$this->folder/here", "$this->folder/storage");
    }

    /**
     * Get the app on the ФОП (or the one given), on the faked terminal, through a session of the terminal's
     * integration, at the place.
     *
     * @param TerminalFiles $files
     * @param array<string, mixed> $place
     * @param int|null $profile
     * @param bool $writes
     *
     * @return TerminalApp
     */
    private function app(TerminalFiles $files, array $place = [], ?int $profile = null, bool $writes = true): TerminalApp
    {
        $integration = Integration::query()->withoutGlobalScopes()->where('organization_id', $this->profile->organization_id)->where('kind', Integration::TERMINAL)->first()
            ?? $this->turnTerminalOn($this->owner, $writes);
        $integration->forceFill(['writes_enabled_at' => $writes ? now() : null, 'writes_enabled_by_user_id' => $writes ? $this->owner->id : null])->save();
        $source = new SessionSource(new TerminalSession($this->owner, $integration->refresh()));

        return new TerminalApp($source, Prompt::terminal(), $this->output, $profile ?? $this->profile->id, 'auto', false, ['TERM' => 'xterm-256color'], $place, $files);
    }

    /**
     * Run the app on the keys, and get the footer's message as it is drawn after the last of them; then `q` quits.
     *
     * @param list<string> $keys
     * @param TerminalFiles $files
     * @param bool $writes
     *
     * @return string
     */
    private function footerAfter(array $keys, TerminalFiles $files, bool $writes = true): string
    {
        Prompt::fake([]);

        return $this->footerOf($this->app($files, writes: $writes), $keys);
    }

    /**
     * Run the app, made on a faked terminal, on the keys, and get the footer's message (its lines joined) as it is
     * drawn after the last of them; then `q` quits.
     *
     * @param TerminalApp $app
     * @param list<string> $keys
     *
     * @return string
     */
    private function footerOf(TerminalApp $app, array $keys): string
    {
        $footer = '';

        foreach ($keys as $key) {
            Prompt::terminal()->shouldReceive('read')->once()->andReturn($key);
        }

        Prompt::terminal()->shouldReceive('read')->once()->andReturnUsing(function () use ($app, &$footer) {
            $lines = array_map(fn (string $line) => trim(Cells::strip($line)), $app->frame());
            $first = array_key_last(array_filter($lines, fn (string $line) => str_starts_with($line, '! ') || str_starts_with($line, '● ')));
            $footer = implode(' ', array_slice($lines, (int) $first));

            return 'q';
        });
        $app->run();

        return $footer;
    }
}
