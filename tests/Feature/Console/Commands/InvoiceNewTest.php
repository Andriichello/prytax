<?php

namespace Tests\Feature\Console\Commands;

use Carbon\CarbonImmutable;
use Core\Models\AuditLog;
use Core\Models\User;
use Illuminate\Filesystem\Filesystem;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use PryTax\Console\Terminal\FormCancelled;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Console\Terminal\NewInvoice;
use PryTax\Console\Terminal\NewInvoiceForm;
use PryTax\Console\Terminal\TerminalApi;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Enums\InvoiceStatus;
use PryTax\Models\Account;
use PryTax\Models\Client;
use PryTax\Models\Contract;
use PryTax\Models\Integration;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class InvoiceNewTest.
 *
 * `prytax:invoice:new`: without a terminal it needs every value the contract needs and `--yes`, and writes nothing
 * without it (exit 1, saying so); with it the draft lands as the web app's form makes it, audited as the terminal's,
 * and `--freeze` freezes it; `--json` prints the API's data on one line; the client and contract are named by id or
 * part of a name; a refusal of the API exits 1 with its message after the option it is of, the tables as they were;
 * nothing is written without changes allowed; a contract the terminal can't make a one-line invoice of is refused. On a
 * terminal the form asks only what the options don't give.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class InvoiceNewTest extends TestCase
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
     * Its client, Brightline Labs LLC.
     *
     * @var Client
     */
    private Client $client;

    /**
     * The client's contract: 45.00 USD an hour, payable in 14 days.
     *
     * @var Contract
     */
    private Contract $contract;

    /**
     * Set up the test: a ФОП with a USD account and a client with an hourly contract, on 5 December 2026, the
     * terminal on with changes allowed.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-05 10:00:00');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $this->owner = $this->userOf($this->profile->organization);
        $this->owner->forceFill(['locale' => 'uk'])->save();
        $this->account = $this->createAccount($this->profile);
        [$this->client, $this->contract] = $this->createClientWithContract($this->profile);
        $this->turnTerminalOn($this->owner, writes: true);
    }

    /**
     * Test that without a terminal and without `--yes` the summary is printed, nothing is written, and the command
     * fails saying so.
     *
     * @return void
     */
    public function testWritesNothingWithoutYes(): void
    {
        $before = $this->tables();

        $code = Artisan::call('prytax:invoice:new', ['--hours' => '86.5', '--no-interaction' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/Разом\s+3.892\.50 USD/u', $output);
        $this->assertMatchesRegularExpression('/Сплатити до\s+14\.12\.2026/u', $output);
        $this->assertStringContainsString(trans('terminal.errors.needs_yes', [], 'uk'), $output);
        $this->assertSame($before, $this->tables());
    }

    /**
     * Test that with `--yes` the draft lands as the web app's form makes a one-line invoice (the client's only
     * contract, the month before this one, the hours at the contract's rate, its defaults), audited as the terminal's.
     *
     * @return void
     */
    public function testCreatesTheDraftWithYes(): void
    {
        $code = Artisan::call('prytax:invoice:new', ['--hours' => '86,5', '--yes' => true, '--locale' => 'en', '--no-interaction' => true]);
        $output = Artisan::output();
        $invoice = Invoice::query()->withoutGlobalScopes()->with('items')->sole();

        $this->assertSame(0, $code, $output);
        $this->assertSame(InvoiceStatus::Draft, $invoice->status);
        $this->assertSame([$this->client->id, $this->contract->id, $this->account->id], [$invoice->client_id, $invoice->contract_id, $invoice->receiving_account_id]);
        $this->assertSame(['2026-11-01', '2026-11-30', '2026-11-30', '2026-12-14'], [$invoice->period_start->toDateString(), $invoice->period_end->toDateString(), $invoice->issued_at->toDateString(), $invoice->due_at->toDateString()]);
        $this->assertSame([['hour', '86.50', '45.00', '3892.50']], $invoice->items->map(fn ($item) => [$item->unit->value, $item->quantity, $item->unit_price, $item->amount])->all());
        $this->assertSame('3892.50', $invoice->total);
        $this->assertMatchesRegularExpression("/^Created: a draft, next number \\S+-2026-11-30-1 \\(#$invoice->id\\)\\.$/m", $output);
        $this->assertAuditedByTheTerminal($invoice, 'created');
    }

    /**
     * Test that `--freeze` freezes the draft, and `--json` prints the freeze's data (the API's answer) on one line; the
     * client, contract and month are named by part of a name, by id and as `2026-10`.
     *
     * @return void
     */
    public function testFreezesItAndPrintsTheApisDataAsJson(): void
    {
        $code = Artisan::call('prytax:invoice:new', [
            '--client' => 'bright',
            '--contract' => (string) $this->contract->id,
            '--period' => '2026-10',
            '--hours' => '10',
            '--freeze' => true,
            '--yes' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();
        $invoice = Invoice::query()->withoutGlobalScopes()->sole();

        $this->assertSame(0, $code, $output);
        $this->assertSame(1, substr_count(trim($output), "\n") + 1);
        $data = json_decode($output, true, flags: JSON_THROW_ON_ERROR);
        $this->assertSame([$invoice->id, 'ready', $invoice->number], [$data['id'], $data['status'], $data['number']]);
        $this->assertSame(InvoiceStatus::Ready, $invoice->status);
        $this->assertSame(['2026-10-01', '2026-10-31', '450.00'], [$invoice->period_start->toDateString(), $invoice->period_end->toDateString(), $invoice->total]);
        $this->assertAuditedByTheTerminal($invoice, 'updated');
    }

    /**
     * Test that `--pdf` saves the frozen invoice's PDF under its own name into the folder the command runs in, saying
     * where on stderr while stdout holds the JSON; and that without `--freeze` it is refused before anything is written.
     *
     * @return void
     */
    public function testSavesTheFrozenInvoicesPdf(): void
    {
        $folder = sys_get_temp_dir() . '/prytax-invoice-new-' . bin2hex(random_bytes(6));
        mkdir($folder);
        $before = (string) getcwd();
        chdir($folder);

        try {
            $refused = Artisan::call('prytax:invoice:new', ['--hours' => '10', '--pdf' => true, '--yes' => true, '--no-interaction' => true]);
            $refusal = Artisan::output();
            $this->assertSame(1, $refused);
            $this->assertSame(trans('terminal.pdf.needs_freeze', [], 'uk') . PHP_EOL, $refusal);
            $this->assertSame(0, Invoice::query()->withoutGlobalScopes()->count());

            $code = Artisan::call('prytax:invoice:new', ['--hours' => '10', '--freeze' => true, '--pdf' => true, '--yes' => true, '--json' => true]);
            $lines = explode(PHP_EOL, trim(Artisan::output()));
            $invoice = Invoice::query()->withoutGlobalScopes()->with('primaryFile')->sole();
            $name = $invoice->primaryFile->name;

            $this->assertSame(0, $code, implode(PHP_EOL, $lines));
            $this->assertSame($invoice->number, json_decode($lines[0], true, flags: JSON_THROW_ON_ERROR)['number']);
            $this->assertSame("Збережено: $folder/$name", $lines[1]);
            $this->assertSame($invoice->primaryFile->contents(), file_get_contents("$folder/$name"));
        } finally {
            chdir($before);
            (new Filesystem)->deleteDirectory($folder);
        }
    }

    /**
     * Test that the values the contract needs are asked for: the client among several, the hours of an hourly
     * contract (not an amount), a month that isn't one, a client that isn't one; nothing is written.
     *
     * @return void
     */
    public function testNeedsEveryValueWithoutATerminal(): void
    {
        $this->inProfile($this->profile, fn () => Client::factory()->create(['profile_id' => $this->profile->id, 'name' => 'Nordwave GmbH', 'abbreviation' => 'NW']));
        $before = $this->tables();
        $refusal = function (array $options): string {
            $this->assertSame(1, Artisan::call('prytax:invoice:new', [...$options, '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));

            return Artisan::output();
        };

        $this->assertStringContainsString('Name the client: --client=<id or part of its name>. Clients: #' . $this->client->id . ' Brightline Labs LLC, #', $refusal(['--hours' => '1']));
        $this->assertStringContainsString(trans('terminal.errors.need_hours', [], 'en'), $refusal(['--client' => 'Brightline']));
        $this->assertStringContainsString(trans('terminal.errors.need_hours', [], 'en'), $refusal(['--client' => 'Brightline', '--amount' => '100']));
        $this->assertStringContainsString('"13.2026" isn\'t a month: give it as 2026-11.', $refusal(['--client' => 'Brightline', '--hours' => '1', '--period' => '13.2026']));
        $this->assertStringContainsString('No client is called "Kestrel". Clients:', $refusal(['--client' => 'Kestrel', '--hours' => '1']));
        $this->assertStringContainsString('Give --hours or --amount, not both.', $refusal(['--hours' => '1', '--amount' => '1']));
        $this->assertSame($before, $this->tables());
    }

    /**
     * Test that a refusal of the API exits 1 with its message after the option it is of, the tables as they were; and
     * nothing is written without changes allowed.
     *
     * @return void
     */
    public function testSaysTheApisRefusalAndWritesNothingWithoutChangesAllowed(): void
    {
        $before = $this->tables();

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--hours' => '99999999.99', '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));
        $this->assertMatchesRegularExpression('/^--hours: .*99999999/mu', Artisan::output());
        $this->assertSame($before, $this->tables());

        Integration::of($this->profile->organization_id, Integration::TERMINAL)->forceFill(['writes_enabled_at' => null])->save();

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--hours' => '1', '--yes' => true, '--no-interaction' => true]));
        $this->assertStringContainsString(trans('terminal.errors.read_only', [], 'uk'), Artisan::output());
        $this->assertSame($before, $this->tables());
    }

    /**
     * Test that a client with charge types of their own rates, which the web app's form puts on the line, is refused
     * with "make it in the web app", as is one without an active contract.
     *
     * @return void
     */
    public function testRefusesWhatOnlyTheWebAppMakes(): void
    {
        $before = $this->tables();
        $this->inProfile($this->profile, fn () => $this->client->chargeTypes()->create(['name' => 'Billable', 'profile_id' => $this->profile->id]));

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--hours' => '1', '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));
        $this->assertStringContainsString('Make this invoice in the web app: the client has charge types with rates of their own.', Artisan::output());

        $this->inProfile($this->profile, fn () => $this->client->chargeTypes()->update(['is_active' => false]));
        $this->inProfile($this->profile, fn () => $this->contract->update(['is_active' => false]));

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--hours' => '1', '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));
        $this->assertStringContainsString('Make this invoice in the web app: the client has no active contract.', Artisan::output());
        $this->assertSame($before, $this->tables());
    }

    /**
     * Test that on a terminal the form asks only what the options don't give (here the hours, after the client and the
     * month given), shows the summary and asks; a no writes nothing.
     *
     * @return void
     */
    public function testTheFormAsksOnlyWhatTheOptionsDontGive(): void
    {
        App::setLocale('uk');
        $session = TerminalSession::open(null);
        $new = new NewInvoice($session, $this->profile);
        $given = ['client' => $new->client('Brightline'), 'month' => CarbonImmutable::create(2026, 10)];

        Prompt::fake(['5', Key::ENTER, Key::LEFT, Key::ENTER]);

        try {
            FormPrompts::run(fn () => (new NewInvoiceForm($new, $given))->run());
            $this->fail('The no was taken for a yes.');
        } catch (FormCancelled) {
            // A no on the summary's question
        }

        $form = Prompt::strippedContent();
        $this->assertStringNotContainsString('Клієнт (', $form);
        $this->assertStringNotContainsString('Місяць (ММ.РРРР)', $form);
        $this->assertStringContainsString('Години (ставка 45.00 USD)', $form);
        $this->assertMatchesRegularExpression('/Період\s+10\.2026/u', $form);
        $this->assertMatchesRegularExpression('/Разом\s+225\.00 USD/u', $form);
        $this->assertSame(0, Invoice::query()->withoutGlobalScopes()->count());

        Prompt::fake(['5', Key::ENTER, Key::ENTER]);
        [, $answer] = FormPrompts::run(fn () => (new NewInvoiceForm($new, $given))->run());

        $this->assertSame(201, $answer->status);
        $this->assertSame('225.00', Invoice::query()->withoutGlobalScopes()->sole()->total);
    }

    /**
     * Test that a month before the contract's start, or more than twelve months ahead of today, is refused (`--period`,
     * and in place on the form, which then takes another), nothing written; and that a month not ended yet is allowed,
     * its summary saying so.
     *
     * @return void
     */
    public function testRefusesAMonthOutsideTheContractAndSaysOneNotEndedYet(): void
    {
        $before = $this->tables();
        $refused = function (string $period, string $message) {
            $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--period' => $period, '--hours' => '1', '--yes' => true, '--no-interaction' => true]));
            $this->assertStringContainsString($message, Artisan::output());
        };

        $refused('2023-03', '«03.2023» — раніше, ніж діє договір (з 13.04.2023).');
        $refused('2099-02', '«02.2099» — більше ніж на рік наперед: не пізніше за 12.2027.');
        $refused('2028-01', 'не пізніше за 12.2027');
        $this->assertSame($before, $this->tables());

        // The month not ended yet: allowed, and said
        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--period' => '2026-12', '--hours' => '1', '--no-interaction' => true]));
        $this->assertMatchesRegularExpression('/Зауважте\s+місяць ще не скінчився \(до 31\.12\.2026\)/u', Artisan::output());
        Artisan::call('prytax:invoice:new', ['--period' => '2026-11', '--hours' => '1', '--no-interaction' => true]);
        $this->assertStringNotContainsString('Зауважте', Artisan::output());

        // On the form: refused in place, then another month taken
        App::setLocale('uk');
        $new = new NewInvoice(TerminalSession::open(null), $this->profile);
        Prompt::fake([...array_fill(0, 7, Key::BACKSPACE), ...str_split('02.2099'), Key::ENTER, ...array_fill(0, 7, Key::BACKSPACE), ...str_split('11.2026'), Key::ENTER, '5', Key::ENTER, Key::LEFT, Key::ENTER]);

        try {
            FormPrompts::run(fn () => (new NewInvoiceForm($new))->run());
        } catch (FormCancelled) {
            // A no on the summary's question
        }

        $this->assertStringContainsString('Місяць — не пізніше за 12.2027, на рік наперед', Prompt::strippedContent());
        $this->assertMatchesRegularExpression('/Період\s+11\.2026/u', Prompt::strippedContent());
        $this->assertSame($before, $this->tables());
    }

    /**
     * Test that a client the terminal can't invoice, named with `--client`, is refused before anything else (here a
     * month too far ahead would be refused next).
     *
     * @return void
     */
    public function testRefusesAClientItCantInvoiceAsSoonAsItIsNamed(): void
    {
        $this->inProfile($this->profile, fn () => $this->client->chargeTypes()->create(['name' => 'Billable', 'profile_id' => $this->profile->id]));

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--client' => 'bright', '--hours' => '1', '--period' => '2099-01', '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));
        $this->assertSame('Make this invoice in the web app: the client has charge types with rates of their own.', trim(Artisan::output()));
    }

    /**
     * Get the rows of the tables a new invoice changes.
     *
     * @return array<string, mixed>
     */
    private function tables(): array
    {
        return [
            'invoices' => DB::table('invoices')->count(),
            'invoice_items' => DB::table('invoice_items')->count(),
            'invoice_payment_sections' => DB::table('invoice_payment_sections')->count(),
            'files' => DB::table('files')->count(),
        ];
    }

    /**
     * Assert that the invoice's audit entry of the event names the terminal as its user agent, and the owner as its
     * causer.
     *
     * @param Invoice $invoice
     * @param string $event
     *
     * @return void
     */
    private function assertAuditedByTheTerminal(Invoice $invoice, string $event): void
    {
        $entry = AuditLog::query()->withoutGlobalScopes()
            ->where('subject_type', $invoice->getMorphClass())
            ->where('subject_id', $invoice->id)
            ->where('event', $event)
            ->latest('id')
            ->first();

        $this->assertNotNull($entry, "No $event entry.");
        $this->assertSame($this->owner->id, (int) $entry->causer_id);
        $this->assertSame(TerminalApi::USER_AGENT, $entry->metadata['user_agent']);
    }
}
