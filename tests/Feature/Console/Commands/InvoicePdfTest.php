<?php

namespace Tests\Feature\Console\Commands;

use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Storage;
use PryTax\Models\Account;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use PryTax\Services\Invoices\InvoiceWriter;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class InvoicePdfTest.
 *
 * `prytax:invoice:pdf`, in a temporary folder (the folder it runs in, and the app's storage): the invoice named by its
 * number in any case or its id; its PDF, the bytes the API gives, saved under its own name into the folder it runs
 * in, never over a file, the full path said on stderr; `--output=-` writes the bytes alone to stdout, `--output` a new
 * file and never over one; run by the launcher, into the run's outbox, said by nobody; a draft and an unknown invoice
 * refused; all of it without changes allowed.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class InvoicePdfTest extends TestCase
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
     * Its USD account.
     *
     * @var Account
     */
    private Account $account;

    /**
     * The temporary folder, with `here/` (the folder the command runs in) and `storage/` (the app's storage).
     *
     * @var string
     */
    private string $folder;

    /**
     * The folder the tests ran in before.
     *
     * @var string
     */
    private string $before;

    /**
     * Set up the test: a ФОП with a USD account, the terminal on without changes allowed, in Ukrainian; the command
     * run in the temporary folder, with the app's storage there.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('api-core.files.disk'));
        $this->travelTo('2026-12-05 10:00:00');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $owner = $this->userOf($this->profile->organization);
        $owner->forceFill(['locale' => 'uk'])->save();
        $this->account = $this->createAccount($this->profile);
        $this->turnTerminalOn($owner);
        $this->folder = sys_get_temp_dir() . '/prytax-invoice-pdf-' . bin2hex(random_bytes(6));
        mkdir("$this->folder/here", 0777, true);
        mkdir("$this->folder/storage", 0777, true);
        $this->before = (string) getcwd();
        chdir("$this->folder/here");
        $this->app->useStoragePath("$this->folder/storage");
    }

    /**
     * Tear down the test: the folder and the environment as they were, the temporary folder removed.
     *
     * @return void
     */
    protected function tearDown(): void
    {
        chdir($this->before);
        putenv('PRYTAX_TERMINAL_HANDOVER');
        putenv('PRYTAX_TERMINAL_RUN');
        (new Filesystem)->deleteDirectory($this->folder);

        parent::tearDown();
    }

    /**
     * Test that the invoice named by its number in any case is saved under its own name into the folder the command
     * runs in, with the API's bytes, never over a file there, and the full path is said.
     *
     * @return void
     */
    public function testSavesThePdfIntoTheFolderItRunsIn(): void
    {
        $invoice = $this->frozenInvoice();
        $name = $invoice->primaryFile->name;

        $first = Artisan::call('prytax:invoice:pdf', ['invoice' => mb_strtolower($invoice->number), '--no-interaction' => true]);
        $firstOutput = Artisan::output();
        $second = Artisan::call('prytax:invoice:pdf', ['invoice' => (string) $invoice->id, '--no-interaction' => true]);
        $secondOutput = Artisan::output();
        $numbered = preg_replace('/\.pdf$/', ' (2).pdf', $name);

        $this->assertSame([0, 0], [$first, $second], $firstOutput . $secondOutput);
        $this->assertSame('Збережено: ' . "$this->folder/here/$name" . PHP_EOL, $firstOutput);
        $this->assertSame('Збережено: ' . "$this->folder/here/$numbered" . PHP_EOL, $secondOutput);
        $this->assertSame($invoice->primaryFile->contents(), file_get_contents("$this->folder/here/$name"));
        $this->assertSame($invoice->primaryFile->contents(), file_get_contents("$this->folder/here/$numbered"));
    }

    /**
     * Test that, where the folder it runs in can't be written, the PDF is saved in the terminal's own folder, and the
     * message says that this is why.
     *
     * @return void
     */
    public function testSaysWhyItSavedElsewhere(): void
    {
        if (function_exists('posix_getuid') && posix_getuid() === 0) {
            $this->markTestSkipped('Root writes into any folder.');
        }

        $invoice = $this->frozenInvoice();
        chmod("$this->folder/here", 0555);

        try {
            $code = Artisan::call('prytax:invoice:pdf', ['invoice' => $invoice->number, '--no-interaction' => true]);
        } finally {
            chmod("$this->folder/here", 0777);
        }

        $this->assertSame(0, $code);
        $this->assertSame("Тека, з якої запущено ($this->folder/here), недоступна для запису, тож збережено: $this->folder/storage/app/terminal/saved/{$invoice->primaryFile->name}" . PHP_EOL, Artisan::output());
    }

    /**
     * Test that `--output=-` writes the PDF's bytes to stdout and nothing else, and saves no file.
     *
     * @return void
     */
    public function testWritesTheBytesToStdout(): void
    {
        $invoice = $this->frozenInvoice();

        $code = Artisan::call('prytax:invoice:pdf', ['invoice' => $invoice->number, '--output' => '-', '--no-interaction' => true]);

        $this->assertSame(0, $code);
        $this->assertSame($invoice->primaryFile->contents(), Artisan::output());
        $this->assertSame(['.', '..'], scandir("$this->folder/here"));
    }

    /**
     * Test that `--output` writes a new file, and refuses one that exists, leaving it as it was.
     *
     * @return void
     */
    public function testWritesWhereTheOutputSaysNeverOverAFile(): void
    {
        $invoice = $this->frozenInvoice();
        file_put_contents("$this->folder/here/taken.pdf", 'mine');

        $written = Artisan::call('prytax:invoice:pdf', ['invoice' => $invoice->number, '--output' => 'new.pdf', '--no-interaction' => true]);
        $refused = Artisan::call('prytax:invoice:pdf', ['invoice' => $invoice->number, '--output' => 'taken.pdf', '--no-interaction' => true]);

        $this->assertSame([0, 1], [$written, $refused]);
        $this->assertSame($invoice->primaryFile->contents(), file_get_contents("$this->folder/here/new.pdf"));
        $this->assertSame('mine', file_get_contents("$this->folder/here/taken.pdf"));
        $this->assertStringContainsString(trans('terminal.pdf.exists', ['path' => "$this->folder/here/taken.pdf"], 'uk'), Artisan::output());
    }

    /**
     * Test that, run by the launcher, the PDF goes into the run's outbox in the app's storage, and nothing is said
     * (the launcher says where it saved it).
     *
     * @return void
     */
    public function testSavesIntoTheRunsOutboxForTheLauncher(): void
    {
        $invoice = $this->frozenInvoice();
        putenv('PRYTAX_TERMINAL_HANDOVER=1');
        putenv('PRYTAX_TERMINAL_RUN=1764940000-4242-17');

        $code = Artisan::call('prytax:invoice:pdf', ['invoice' => $invoice->number, '--no-interaction' => true]);
        $outbox = "$this->folder/storage/app/terminal/outbox/1764940000-4242-17";

        $this->assertSame(0, $code);
        $this->assertSame('', Artisan::output());
        $this->assertSame($invoice->primaryFile->contents(), file_get_contents("$outbox/{$invoice->primaryFile->name}"));
        $this->assertSame(['.', '..'], scandir("$this->folder/here"));
    }

    /**
     * Test that a draft is refused, saying to freeze it first, and an invoice that isn't there is named; nothing saved.
     *
     * @return void
     */
    public function testRefusesADraftAndAnUnknownInvoice(): void
    {
        [$client, $contract] = $this->createClientWithContract($this->profile);
        $draft = $this->inProfile($this->profile, fn () => app(InvoiceWriter::class)->create($this->profile, [
            'client_id' => $client->id,
            'contract_id' => $contract->id,
            'receiving_account_id' => $this->account->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'items' => [['quantity' => '10']],
        ]));

        $refused = Artisan::call('prytax:invoice:pdf', ['invoice' => (string) $draft->id, '--no-interaction' => true]);
        $refusal = Artisan::output();
        $unknown = Artisan::call('prytax:invoice:pdf', ['invoice' => 'NO-SUCH-1', '--no-interaction' => true]);

        $this->assertSame([1, 1], [$refused, $unknown]);
        $this->assertSame(trans('terminal.pdf.draft', [], 'uk') . PHP_EOL, $refusal);
        $this->assertSame(trans('terminal.errors.no_invoice', ['invoice' => 'NO-SUCH-1'], 'uk') . PHP_EOL, Artisan::output());
        $this->assertSame(['.', '..'], scandir("$this->folder/here"));
    }

    /**
     * Create a frozen invoice of the ФОП, with its PDF.
     *
     * @return Invoice
     */
    private function frozenInvoice(): Invoice
    {
        return $this->createFrozenInvoice($this->profile, $this->account)->load('primaryFile');
    }
}
