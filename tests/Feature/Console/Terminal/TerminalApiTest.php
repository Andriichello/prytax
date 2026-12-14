<?php

namespace Tests\Feature\Console\Terminal;

use ArrayObject;
use Core\Helpers\CurrentOrganization;
use Core\Models\AuditLog;
use Core\Models\File;
use Core\Models\Organization;
use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\Storage;
use PryTax\Console\Terminal\ApiAnswer;
use PryTax\Console\Terminal\SessionEnded;
use PryTax\Console\Terminal\TerminalApi;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Console\Terminal\TerminalText;
use PryTax\Enums\DeclarationStatus;
use PryTax\Helpers\CurrentProfile;
use PryTax\Models\Client;
use PryTax\Models\Integration;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use PryTax\Services\Api\InProcessApi;
use PryTax\Services\Invoices\InvoiceWriter;
use PryTax\Services\Taxes\DeadlineScheduler;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalApiTest.
 *
 * The terminal's way to write (builds.md §8): through the app's own API, in-process, as its acting user, on real
 * endpoints: a write lands and its audit entry names the terminal; the API refuses a viewer, and a locked quarter
 * with its message in the session's language; a file comes back with its bytes; a read the API computes keeps
 * nothing; the process's locale, signed-in user and organization are as before; and nothing is sent while changes
 * aren't allowed or once the terminal is turned off.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalApiTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * Test that a write lands as the API makes it, as the acting user, and its audit entry carries the terminal's user
     * agent.
     *
     * @return void
     */
    public function testWritesThroughTheApiAndTheAuditNamesTheTerminal(): void
    {
        $profile = $this->createProfile();
        $owner = $this->userOf($profile->organization);
        $session = $this->terminalSession($owner, writes: true);

        $answer = $session->apiWrite('POST', "profiles/$profile->id/clients", ['name' => 'Nordwave GmbH', 'abbreviation' => 'NW', 'currency' => 'EUR']);

        $this->assertSame(201, $answer->status);
        $this->assertSame('Nordwave GmbH', $answer->data()['name']);
        $client = Client::query()->withoutGlobalScopes()->findOrFail($answer->data()['id']);
        $entry = AuditLog::query()->withoutGlobalScopes()
            ->where('subject_type', $client->getMorphClass())
            ->where('subject_id', $client->id)
            ->where('event', 'created')
            ->sole();
        $this->assertSame($owner->id, (int) $entry->causer_id);
        $this->assertSame(TerminalApi::USER_AGENT, $entry->metadata['user_agent']);
    }

    /**
     * Test that a signal arriving while a write runs takes effect only once the write has returned, so the process
     * never ends between the write and its idempotency key.
     *
     * @return void
     */
    public function testHoldsSignalsBackWhileAWriteRuns(): void
    {
        if (!function_exists('pcntl_sigprocmask') || !function_exists('posix_kill')) {
            $this->markTestSkipped('pcntl and posix are needed.');
        }

        $profile = $this->createProfile();
        $session = $this->terminalSession($this->userOf($profile->organization), writes: true);
        $order = new ArrayObject;
        $this->app->instance(TerminalApi::class, new class(app(InProcessApi::class), $order) extends TerminalApi
        {
            /**
             * @param InProcessApi $api
             * @param ArrayObject<int, string> $order
             */
            public function __construct(InProcessApi $api, private readonly ArrayObject $order)
            {
                parent::__construct($api);
            }

            /**
             * {@inheritDoc}
             */
            public function call(User $user, string $method, string $path, array $query = [], ?array $body = null, array $headers = []): ApiAnswer
            {
                posix_kill(getmypid(), SIGTERM);
                $answer = parent::call($user, $method, $path, $query, $body, $headers);
                $this->order[] = 'write';

                return $answer;
            }
        });
        $previous = pcntl_signal_get_handler(SIGTERM);
        $async = pcntl_async_signals(true);
        pcntl_signal(SIGTERM, function () use ($order): void {
            $order[] = 'signal';
        });

        try {
            $answer = $session->apiWrite('POST', "profiles/$profile->id/clients", ['name' => 'Nordwave GmbH', 'abbreviation' => 'NW', 'currency' => 'EUR']);
        } finally {
            pcntl_signal(SIGTERM, $previous);
            pcntl_async_signals($async);
        }

        $this->assertSame(201, $answer->status);
        $this->assertSame(['write', 'signal'], $order->getArrayCopy());
    }

    /**
     * Test that a viewer as the acting user is refused by the API's policy, and nothing is written.
     *
     * @return void
     */
    public function testTheApiRefusesAViewerAsTheActor(): void
    {
        $profile = $this->createProfile();
        $owner = $this->userOf($profile->organization);
        $this->turnTerminalOn($owner, writes: true, actor: $this->userOf($profile->organization, 'viewer'));

        $answer = TerminalSession::open(null)->apiWrite('POST', "profiles/$profile->id/clients", ['name' => 'Nordwave GmbH']);

        $this->assertSame(403, $answer->status);
        // The policy's bare English line is the terminal's own message, naming the role
        $this->assertSame(TerminalText::roleRefuses('write', 'viewer'), $answer->message());
        $this->assertStringNotContainsString('unauthorized', (string) $answer->message());
        $this->assertSame(0, Client::query()->withoutGlobalScopes()->count());
    }

    /**
     * Test that a receipt in a declared quarter comes back refused with the API's message, in the session's
     * language, and nothing is written.
     *
     * @return void
     */
    public function testALockedQuartersRefusalComesBackAsItsMessage(): void
    {
        $profile = $this->createProfile();
        $session = $this->terminalSession($this->userOf($profile->organization), writes: true);
        $account = $this->createAccount($profile);
        $this->cacheRates(['USD' => ['2026-05-06' => '41.3478']]);
        $period = $this->inProfile($profile, fn () => app(DeadlineScheduler::class)->ensure($profile, 2026, 2));
        $period->forceFill(['declaration_status' => DeclarationStatus::Accepted, 'locked_at' => now()])->save();
        $receipt = [...$this->withoutInvoice($profile), 'amount' => '100.00', 'received_to_account_id' => $account->id, 'received_at' => '2026-05-06'];

        App::setLocale('en');
        $english = $session->apiWrite('POST', "profiles/$profile->id/payments", $receipt);
        App::setLocale('uk');
        $ukrainian = $session->apiWrite('POST', "profiles/$profile->id/payments", $receipt);

        $this->assertSame(409, $english->status);
        $this->assertSame('Quarter 2 of 2026 is locked by its submitted declaration. Give a correction note to change it.', $english->message());
        $this->assertSame('2-й квартал 2026 уже задекларовано. Опишіть уточнення, щоб змінити його.', $ukrainian->message());
        $this->assertDatabaseCount('payments', 0);
    }

    /**
     * Test that a file comes back with its name, type and bytes.
     *
     * @return void
     */
    public function testAFileComesBackWithItsBytes(): void
    {
        Storage::fake((string) config('api-core.files.disk'));
        $profile = $this->createProfile();
        $session = $this->terminalSession($this->userOf($profile->organization));
        $invoice = $this->createDraft($profile);
        $file = $this->inProfile($profile, fn () => $invoice->attachFile(
            UploadedFile::fake()->createWithContent('Рахунок 7.pdf', "%PDF-1.4\n%%EOF\n"),
            null,
            Invoice::UPLOADED_COLLECTION,
        ));

        $answer = $session->apiRead("profiles/$profile->id/invoices/$invoice->id/files/$file->id/download");

        $this->assertSame(200, $answer->status);
        $this->assertNull($answer->body);
        $this->assertSame(['name' => 'Рахунок 7.pdf', 'type' => 'application/pdf', 'bytes' => "%PDF-1.4\n%%EOF\n"], $answer->file);
    }

    /**
     * Test that a frozen invoice's PDF comes back from the real endpoint with the bytes stored, under its file name,
     * without changes allowed; and that a generated PDF whose file is missing comes back rendered again (a PDF) and
     * stays attached, as the web app's GET keeps it: the next read finds that file and stores nothing more.
     *
     * @return void
     */
    public function testAnInvoicesPdfComesBackWithTheStoredBytes(): void
    {
        Storage::fake((string) config('api-core.files.disk'));
        $profile = $this->createProfile();
        $session = $this->terminalSession($this->userOf($profile->organization));
        $invoice = $this->createFrozenInvoice($profile, $this->createAccount($profile))->load('primaryFile');
        $stored = $invoice->primaryFile->contents();

        $answer = $session->invoicePdf($profile->id, $invoice->id);

        $this->assertSame(200, $answer->status);
        $this->assertStringStartsWith('%PDF-', $stored);
        $this->assertSame($stored, $answer->file['bytes']);
        $this->assertSame($invoice->primaryFile->name, $answer->file['name']);
        $this->assertSame('application/pdf', $answer->file['type']);

        $invoice->primaryFile->storage()->delete($invoice->primaryFile->path);
        $again = $session->invoicePdf($profile->id, $invoice->id);

        $this->assertSame(200, $again->status);
        $this->assertStringStartsWith('%PDF-', $again->file['bytes']);
        $rendered = $invoice->fresh()->load('primaryFile')->primaryFile;
        $this->assertNotSame($invoice->primary_file_id, $rendered->id);
        $this->assertTrue($rendered->isStored());
        $this->assertSame($again->file['bytes'], $rendered->contents());

        $files = File::query()->withoutGlobalScopes()->count();
        $stored = Storage::disk((string) config('api-core.files.disk'))->allFiles();
        $third = $session->invoicePdf($profile->id, $invoice->id);

        $this->assertSame($again->file['bytes'], $third->file['bytes']);
        $this->assertSame($rendered->id, $invoice->fresh()->primary_file_id);
        $this->assertSame($files, File::query()->withoutGlobalScopes()->count());
        $this->assertSame($stored, Storage::disk((string) config('api-core.files.disk'))->allFiles());
    }

    /**
     * Test that a read through the API keeps nothing, and that after a request the locale, the signed-in user and
     * guard, and the current organization and ФОП are as before it.
     *
     * @return void
     */
    public function testLeavesTheProcessAsItWas(): void
    {
        $profile = $this->createProfile();
        $owner = $this->userOf($profile->organization);
        $owner->forceFill(['locale' => 'en'])->save();
        $session = $this->terminalSession($owner, writes: true);
        $clients = Client::query()->withoutGlobalScopes()->count();
        App::setLocale('uk');
        $guard = Auth::getDefaultDriver();

        $read = $session->apiRead("profiles/$profile->id/clients", method: 'POST', body: ['name' => 'Rolled back GmbH', 'abbreviation' => 'RB', 'currency' => 'EUR']);
        $session->apiWrite('POST', "profiles/$profile->id/clients", ['name' => 'Nordwave GmbH', 'abbreviation' => 'NW', 'currency' => 'EUR']);

        $this->assertSame(201, $read->status);
        $this->assertSame($clients + 1, Client::query()->withoutGlobalScopes()->count());
        $this->assertSame('uk', App::getLocale());
        $this->assertNull(Auth::user());
        $this->assertSame($guard, Auth::getDefaultDriver());
        $this->assertNull(CurrentOrganization::id());
        $this->assertNull(CurrentProfile::id());

        $other = $this->userOf(Organization::factory()->create());
        Auth::setUser($other);
        CurrentProfile::set($profile);
        $session->apiWrite('POST', "profiles/$profile->id/clients", ['name' => 'Brightline Labs LLC', 'abbreviation' => 'BL', 'currency' => 'USD']);

        $this->assertTrue(Auth::user()->is($other));
        $this->assertSame($profile->id, CurrentProfile::id());
    }

    /**
     * Test that nothing is sent while changes aren't allowed, or once the terminal is turned off meanwhile, and a ФОП
     * the integration doesn't allow isn't reached; while reads through the API need no changes allowed.
     *
     * @return void
     */
    public function testWritesNothingWithoutChangesAllowed(): void
    {
        $organization = Organization::factory()->create();
        $profile = $this->createProfile($organization);
        $hidden = $this->createProfile($organization);
        $session = $this->terminalSession($this->userOf($organization), profileIds: [$profile->id]);
        $integration = Integration::of($organization->id, Integration::TERMINAL);

        $this->assertSame(200, $session->apiRead("profiles/$profile->id/clients")->status);
        $this->assertRefusedWith(trans('terminal.errors.read_only'), fn () => $session->apiWrite('POST', "profiles/$profile->id/clients", ['name' => 'Nordwave GmbH']));

        $integration->forceFill(['writes_enabled_at' => now()])->save();
        $this->assertRefusedWith(trans('terminal.errors.hidden_profile', ['id' => $hidden->id]), fn () => $session->apiWrite('POST', "profiles/$hidden->id/clients", ['name' => 'Nordwave GmbH']));

        $integration->forceFill(['enabled_at' => null, 'disabled_at' => now()])->save();
        $this->expectException(SessionEnded::class);

        try {
            $session->apiWrite('POST', "profiles/$profile->id/clients", ['name' => 'Nordwave GmbH']);
        } finally {
            $this->assertSame(0, Client::query()->withoutGlobalScopes()->count());
        }
    }

    /**
     * Assert that the call is refused with the message.
     *
     * @param string $message
     * @param callable(): mixed $call
     *
     * @return void
     */
    protected function assertRefusedWith(string $message, callable $call): void
    {
        try {
            $call();
            $this->fail("It wasn't refused: $message");
        } catch (TerminalException $exception) {
            $this->assertSame($message, $exception->getMessage());
        }
    }

    /**
     * Create a draft invoice of the profile.
     *
     * @param Profile $profile
     *
     * @return Invoice
     */
    protected function createDraft(Profile $profile): Invoice
    {
        $account = $this->createAccount($profile);
        [$client, $contract] = $this->createClientWithContract($profile);

        return $this->inProfile($profile, fn () => app(InvoiceWriter::class)->create($profile, [
            'client_id' => $client->id,
            'contract_id' => $contract->id,
            'receiving_account_id' => $account->id,
            'period_start' => '2026-09-01',
            'period_end' => '2026-09-30',
            'items' => [['quantity' => '1']],
        ]));
    }
}
