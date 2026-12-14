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
use PryTax\Console\Terminal\TerminalException;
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
        $this->assertStringContainsString('Give --hours or --amount, not both.', $refusal(['--client' => 'Brightline', '--hours' => '1', '--amount' => '1']));
        $this->assertStringContainsString(trans('terminal.errors.one_value', [], 'en'), $refusal(['--client' => 'Brightline', '--hours' => '1', '--hours' => ['1', '2']]));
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
     * Test that a client with work types and no earlier invoice to repeat is refused with "make the first one in the
     * web app", as is one without an active contract.
     *
     * @return void
     */
    public function testRefusesWhatOnlyTheWebAppMakes(): void
    {
        $before = $this->tables();
        $this->inProfile($this->profile, fn () => $this->client->chargeTypes()->create(['name' => 'Billable', 'profile_id' => $this->profile->id]));

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--hours' => '1', '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));
        $this->assertStringContainsString(trans('terminal.new_invoice.web_only', ['reason' => trans('terminal.new_invoice.reasons.first_in_web', [], 'en')], 'en'), Artisan::output());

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
     * Test that the summary warns of a due date already past (repeating the last invoice for an old month), without
     * refusing it, and says nothing of one still ahead.
     *
     * @return void
     */
    public function testWarnsOfADueDateAlreadyPast(): void
    {
        $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-08-01', 'period_end' => '2026-08-31', 'items' => [['quantity' => '1']]]);
        $options = ['--client' => 'Brightline', '--as-last' => true, '--hours' => '10', '--no-interaction' => true];

        $this->assertSame(1, Artisan::call('prytax:invoice:new', [...$options, '--period' => '2026-09']));
        $this->assertMatchesRegularExpression('/Сплатити до\s+14\.10\.2026\n.*Зауважте\s+термін оплати \(14\.10\.2026\) вже минув\n/su', Artisan::output());

        $this->assertSame(0, Artisan::call('prytax:invoice:new', [...$options, '--period' => '2026-09', '--yes' => true, '--locale' => 'en']));
        $this->assertStringContainsString('the due date (2026-10-14) has already passed', Artisan::output());

        Artisan::call('prytax:invoice:new', [...$options, '--period' => '2026-11']);
        $this->assertStringNotContainsString('термін оплати', Artisan::output());
    }

    /**
     * Test the month a new invoice starts with, which the summary and the stored invoice then carry: the one before
     * today's without an invoice to repeat; repeating the last one, the month after the one its period ends in (also
     * one ending mid-month), never later than today's.
     *
     * @return void
     */
    public function testDefaultsTheMonthAfterTheLastInvoice(): void
    {
        App::setLocale('uk');
        $cases = [
            'none' => [null, '11.2026', '2026-11'],
            'last month' => [['2026-11-01', '2026-11-30'], '12.2026', '2026-12'],
            'the month before last' => [['2026-10-01', '2026-10-31'], '11.2026', '2026-11'],
            'mid-month' => [['2026-09-16', '2026-10-15'], '11.2026', '2026-11'],
            'this month already' => [['2026-12-01', '2026-12-31'], '12.2026', '2026-12'],
        ];

        foreach ($cases as $case => [$period, $shown, $stored]) {
            $name = 'Client ' . ucwords($case);
            [$client, $contract] = $this->createClientWithContract($this->profile, ['name' => $name, 'abbreviation' => strtoupper(substr(md5($case), 0, 4))]);

            if ($period !== null) {
                $this->createInvoiceOf($this->profile, $this->account, $contract, ['period_start' => $period[0], 'period_end' => $period[1], 'items' => [['quantity' => '1']]]);
            }

            $new = new NewInvoice(TerminalSession::open(null), $this->profile);
            // The way (as the last one, first) where there is one to repeat, the month as filled in, a line's hours, create
            Prompt::fake([...($period === null ? [] : [Key::ENTER]), Key::ENTER, '7', Key::ENTER, Key::ENTER]);
            [, $answer] = FormPrompts::run(fn () => (new NewInvoiceForm($new, ['client' => $new->client($name)]))->run());
            $form = Prompt::strippedContent();

            $this->assertSame(201, $answer->status, $case);
            $this->assertMatchesRegularExpression("/┌ Місяць \\(ММ\\.РРРР\\) ─+┐\n │ " . preg_quote($shown, '/') . ' +│/u', $form, $case);
            $this->assertMatchesRegularExpression('/Період\s+' . preg_quote($shown, '/') . '/u', $form, $case);
            $invoice = Invoice::query()->withoutGlobalScopes()->where('client_id', $client->id)->latest('id')->first();
            $this->assertSame([$stored . '-01', CarbonImmutable::parse($stored . '-01')->endOfMonth()->toDateString()], [$invoice->period_start->toDateString(), $invoice->period_end->toDateString()], $case);
        }
    }

    /**
     * Test that the summary names the client's invoices under the contract that already cover the month (a draft by
     * its next number, a frozen one by its number; not a cancelled one, nor another contract's), in the form and in the
     * printed summary, without refusing; that it labels the number a draft will get as the next one; and that one
     * line shows the description that will stand on the invoice.
     *
     * @return void
     */
    public function testSaysAnInvoiceAlreadyCoversTheMonth(): void
    {
        $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'items' => [['quantity' => '1']]], false);
        $frozen = $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-11-16', 'period_end' => '2026-12-15', 'items' => [['quantity' => '1']]]);
        $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-10-01', 'period_end' => '2026-11-15', 'items' => [['quantity' => '1']]])
            ->forceFill(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now()])->save();
        [, $other] = $this->createClientWithContract($this->profile, ['name' => 'Zephyr Works', 'abbreviation' => 'ZW']);
        $this->createInvoiceOf($this->profile, $this->account, $other, ['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'items' => [['quantity' => '1']]]);
        $preview = (new NewInvoice(TerminalSession::open(null), $this->profile))->overlapping(['id' => $this->client->id], ['id' => $this->contract->id], CarbonImmutable::create(2026, 11));

        $this->assertCount(2, $preview);
        $this->assertMatchesRegularExpression('/^\S+ \S+-2026-11-30-\d+$/u', $preview[0]);
        $this->assertSame($frozen->number, $preview[1]);

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--client' => 'Brightline', '--period' => '2026-11', '--hours' => '10', '--no-interaction' => true]));
        $output = Artisan::output();
        $this->assertMatchesRegularExpression('/Зауважте\s+за 11\.2026 вже є інвойс: чернетка \S+, ' . preg_quote($frozen->number, '/') . '\n/u', $output);
        $this->assertMatchesRegularExpression('/Позиція\s+IT services in accordance with the Service Agreement dated April 13, 2023\n\s+10 год × 45\.00 = 450\.00 USD\n/u', $output);
        $this->assertMatchesRegularExpression('/Наступний номер\s+\S+-2026-11-30-\d/u', $output);
        $this->assertStringNotContainsString('Номер ', $output);

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--client' => 'Brightline', '--period' => '2026-09', '--hours' => '10', '--no-interaction' => true]));
        $this->assertStringNotContainsString('вже є інвойс', Artisan::output());

        // On the form, in English
        App::setLocale('en');
        $new = new NewInvoice(TerminalSession::open(null), $this->profile);
        Prompt::fake([Key::DOWN, Key::ENTER, '1', '0', Key::ENTER, Key::ENTER]);
        [, $answer] = FormPrompts::run(fn () => (new NewInvoiceForm($new, ['client' => $new->client('Brightline'), 'month' => CarbonImmutable::create(2026, 12)]))->run());

        $this->assertSame(201, $answer->status);
        $this->assertMatchesRegularExpression('/Note\s+there is already an invoice for 2026-12: ' . preg_quote($frozen->number, '/') . '/u', Prompt::strippedContent());
        $this->assertMatchesRegularExpression('/Next number\s+\S+-2026-12-31-\d/u', Prompt::strippedContent());
    }

    /**
     * Test that a month beginning after the contract's end is refused, as `--period` and in place on the form, while
     * the month it ends in is taken.
     *
     * @return void
     */
    public function testRefusesAMonthAfterTheContractEnded(): void
    {
        DB::table('contracts')->where('id', $this->contract->id)->update(['ends_at' => '2026-11-15']);
        $before = $this->tables();

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--period' => '2026-12', '--hours' => '1', '--yes' => true, '--no-interaction' => true]));
        $this->assertStringContainsString('«12.2026» — пізніше, ніж діє договір (до 15.11.2026).', Artisan::output());
        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--period' => '2026-12', '--hours' => '1', '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));
        $this->assertStringContainsString('"2026-12" begins after the contract ends (on 2026-11-15).', Artisan::output());
        $this->assertSame($before, $this->tables());

        App::setLocale('uk');
        $new = new NewInvoice(TerminalSession::open(null), $this->profile);
        Prompt::fake([...array_fill(0, 7, Key::BACKSPACE), ...str_split('12.2026'), Key::ENTER, ...array_fill(0, 7, Key::BACKSPACE), ...str_split('11.2026'), Key::ENTER, '5', Key::ENTER, Key::ENTER]);
        [, $answer] = FormPrompts::run(fn () => (new NewInvoiceForm($new))->run());

        $this->assertStringContainsString('Договір діє до 15.11.2026: місяць — не пізніше за 11.2026', Prompt::strippedContent());
        $this->assertSame(201, $answer->status);
        $this->assertSame('2026-11-01', Invoice::query()->withoutGlobalScopes()->sole()->period_start->toDateString());
    }

    /**
     * Test that a last invoice the terminal can't repeat whatever the month (here a project no longer active) is
     * refused as soon as the client and contract are known: on the form before the month is asked, and by the command
     * before the month given is looked at.
     *
     * @return void
     */
    public function testRefusesALastInvoiceItCantRepeatBeforeTheMonth(): void
    {
        [, , , $ids] = $this->createClientWithWorkTypes($this->profile, $this->account, ['name' => 'Kestrel Studio', 'abbreviation' => 'KS']);
        DB::table('projects')->where('id', $ids['CORE'])->update(['is_active' => false]);
        App::setLocale('uk');
        $new = new NewInvoice(TerminalSession::open(null), $this->profile);
        Prompt::fake([]);

        try {
            FormPrompts::run(fn () => (new NewInvoiceForm($new, ['client' => $new->client('Kestrel')]))->run());
            $this->fail('The form went on.');
        } catch (TerminalException $refused) {
            $this->assertStringContainsString('проєкт CORE позиції 2 більше не активний', $refused->getMessage());
        }

        $this->assertStringNotContainsString('Місяць', Prompt::strippedContent());

        $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--client' => 'Kestrel', '--period' => '2099-01', '--hours' => ['1', '1'], '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));
        $this->assertStringContainsString('the project CORE of line 2 is no longer active', Artisan::output());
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
        $this->assertSame(trans('terminal.new_invoice.web_only', ['reason' => trans('terminal.new_invoice.reasons.first_in_web', [], 'en')], 'en'), trim(Artisan::output()));
    }

    /**
     * Test that the invoice repeated is the contract's latest with lines by period end, then issue date, then id, among
     * those neither drafts nor cancelled nor deleted, an uploaded one too; and none without one.
     *
     * @return void
     */
    public function testChoosesTheLastInvoiceToRepeat(): void
    {
        $new = new NewInvoice(TerminalSession::open(null), $this->profile);
        $this->assertNull($new->template(['id' => $this->contract->id]));

        $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-09-01', 'period_end' => '2026-09-30', 'items' => [['quantity' => '1']]]);
        // The same period end and issue date as the next one, which is later by id
        $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'items' => [['quantity' => '2']]]);
        $latest = $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-10-15', 'period_end' => '2026-10-31', 'items' => [['quantity' => '3']]]);
        $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'items' => [['quantity' => '4']]], false);
        $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['period_start' => '2026-12-01', 'period_end' => '2026-12-31', 'items' => [['quantity' => '5']]])->forceFill(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now()])->save();
        $this->assertSame([$latest->id, '3.00'], [$this->templateOf()['id'], $this->templateOf()['items'][0]['quantity']]);

        // An uploaded invoice with lines under the contract, of a later period: repeated, its lines re-rated
        $external = $this->createInvoiceOf($this->profile, $this->account, $this->contract, ['source' => 'external', 'number' => 'EXT-7', 'total' => '100.00', 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'items' => [['unit' => 'fixed', 'quantity' => '1', 'unit_price' => '100.00', 'description' => 'Uploaded']]], false);
        DB::table('invoices')->where('id', $external->id)->update(['status' => 'sent']);
        $this->assertSame($external->id, $this->templateOf()['id']);
    }

    /**
     * Test that the lines of the last one are taken from repeated options without a terminal: each `--hours` for an hour
     * line and each `--amount` for a fixed line in the lines' order (`--hours=0` leaving one out), each
     * `--description` for a line of any kind in the lines' order (empty keeping its own); the summary printed numbers
     * the lines and names each one's option; the rows stored are the lines kept, in order, at the new period's rates.
     *
     * @return void
     */
    public function testRepeatsTheLinesFromRepeatedOptions(): void
    {
        [, $contract, , $ids] = $this->createClientWithWorkTypes($this->profile, $this->account, ['name' => 'Kestrel Studio', 'abbreviation' => 'KS']);
        $this->createInvoiceOf($this->profile, $this->account, $contract, ['items' => [
            ['project_id' => $ids['PROTO'], 'charge_type_id' => $ids['Billable'], 'quantity' => '80'],
            ['unit' => 'fixed', 'quantity' => '1', 'unit_price' => '500.00', 'description' => 'Hosting — October 2026'],
            ['project_id' => $ids['CORE'], 'charge_type_id' => $ids['Overhead'], 'quantity' => '6.5'],
        ]]);
        $options = ['--client' => 'Kestrel', '--hours' => ['80', '0'], '--amount' => ['600'], '--description' => ['', 'Hosting and support'], '--locale' => 'en', '--no-interaction' => true];
        $before = $this->tables();

        $this->assertSame(1, Artisan::call('prytax:invoice:new', $options));
        $summary = Artisan::output();
        $this->assertMatchesRegularExpression('/Line 1 +PROTO · Billable\n +IT services[^\n]*\n +80 h × 50\.00 = 4.000\.00 USD \(--hours #1\)\n  Line 2 +Hosting and support\n +600\.00 USD \(--amount #1\)\n  Line 3 +CORE · Overhead\n +IT services[^\n]*\n +left out \(--hours #2\)\n  Total +4.600\.00 USD/u', $summary);
        $this->assertSame($before, $this->tables());

        $this->assertSame(0, Artisan::call('prytax:invoice:new', [...$options, '--yes' => true]), Artisan::output());
        $invoice = Invoice::query()->withoutGlobalScopes()->where('period_start', '2026-11-01')->with('items')->sole();
        $this->assertSame([
            [1, 'PROTO', 'Billable', 'hour', '80.00', '50.00', '4000.00'],
            [2, null, null, 'fixed', '1.00', '600.00', '600.00'],
        ], $invoice->items->map(fn ($item) => [$item->position, $item->project_code, $item->charge_type, $item->unit->value, $item->quantity, $item->unit_price, $item->amount])->all());
        $this->assertSame('Hosting and support', $invoice->items[1]->description);
        $this->assertSame('4600.00', $invoice->total);
    }

    /**
     * Test that the options of the lines are refused where they don't fit: values for some lines only, more
     * descriptions than lines, every line left out, `--as-last` without an invoice to repeat, `--description` for one
     * line; a 422 of a line is said after the option that gave it; nothing written.
     *
     * @return void
     */
    public function testRefusesOptionsThatDontFitTheLines(): void
    {
        [, , $template] = $this->createClientWithWorkTypes($this->profile, $this->account, ['name' => 'Kestrel Studio', 'abbreviation' => 'KS']);
        $before = $this->tables();
        $refusal = function (array $options): string {
            $this->assertSame(1, Artisan::call('prytax:invoice:new', [...$options, '--yes' => true, '--locale' => 'en', '--no-interaction' => true]));

            return Artisan::output();
        };

        $this->assertStringContainsString("The last invoice, $template->number, has hour lines: 2, fixed lines: 0.", $refusal(['--client' => 'Kestrel', '--hours' => ['80']]));
        $this->assertStringContainsString("The last invoice, $template->number, has hour lines: 2, fixed lines: 0.", $refusal(['--client' => 'Kestrel']));
        $this->assertStringContainsString('has 2 lines: give --description at most that many times', $refusal(['--client' => 'Kestrel', '--hours' => ['1', '1'], '--description' => ['a', 'b', 'c']]));
        $this->assertStringContainsString(trans('terminal.errors.no_lines', [], 'en'), $refusal(['--client' => 'Kestrel', '--hours' => ['0', '0']]));
        $this->assertStringContainsString(trans('terminal.errors.no_template', [], 'en'), $refusal(['--client' => 'Brightline', '--as-last' => true, '--hours' => ['1']]));
        $this->assertStringContainsString(trans('terminal.errors.description_one_line', [], 'en'), $refusal(['--client' => 'Brightline', '--hours' => ['1'], '--description' => ['x']]));
        $this->assertMatchesRegularExpression('/^--hours #2: .*99999999/mu', $refusal(['--client' => 'Kestrel', '--hours' => ['1', '99999999.99']]));
        $this->assertSame($before, $this->tables());
    }

    /**
     * Test that what the terminal can't repeat faithfully is refused to the web app, saying why, nothing written: an
     * adjustment, a contract now in another currency, a project no longer active or gone, a work type no longer active,
     * a work type without a rate for the new period, a line in pieces, a fixed line of another quantity than one.
     *
     * @return void
     */
    public function testRefusesWhatItCantRepeatFaithfully(): void
    {
        $cases = [
            'adjustment' => [fn ($contract, $template, $ids) => DB::table('invoices')->where('id', $template->id)->update(['adjustment_amount' => '-100.00', 'adjustment_label' => 'Discount', 'total' => '3727.50']), "has an adjustment (\u{2212}100.00 USD, «Discount»)"],
            'currency' => [fn ($contract) => DB::table('contracts')->where('id', $contract->id)->update(['currency' => 'EUR']), 'is in USD, and the contract now in EUR'],
            'project inactive' => [fn ($contract, $template, $ids) => DB::table('projects')->where('id', $ids['CORE'])->update(['is_active' => false]), 'the project CORE of line 2 is no longer active'],
            'project gone' => [fn ($contract, $template, $ids) => DB::table('projects')->where('id', $ids['PROTO'])->delete(), 'the project PROTO of line 1 is gone'],
            'work type inactive' => [fn ($contract, $template, $ids) => DB::table('charge_types')->where('id', $ids['Overhead'])->update(['is_active' => false]), 'the work type Overhead of line 2 is no longer active'],
            'no rate' => [function ($contract, $template, $ids) {
                DB::table('contract_rates')->where('contract_id', $contract->id)->whereNull('charge_type_id')->delete();
                DB::table('contract_rates')->where('charge_type_id', $ids['Overhead'])->update(['effective_from' => '2027-01-01']);
            }, 'the contract has no hourly rate for 2026-11 for line 2 (Overhead)'],
            'pieces' => [fn ($contract, $template) => DB::table('invoice_items')->where('invoice_id', $template->id)->where('position', 1)->update(['unit' => 'item']), 'line 1 is counted in pieces'],
            'fixed quantity' => [fn ($contract, $template) => DB::table('invoice_items')->where('invoice_id', $template->id)->where('position', 2)->update(['unit' => 'fixed', 'quantity' => '2']), 'line 2 is a fixed amount 2.00 times'],
        ];

        foreach ($cases as $case => [$change, $reason]) {
            $name = 'Client ' . str_replace(' ', '', ucwords($case));
            [, $contract, $template, $ids] = $this->createClientWithWorkTypes($this->profile, $this->account, ['name' => $name, 'abbreviation' => strtoupper(substr(md5($case), 0, 4))]);
            $change($contract, $template, $ids);
            $before = $this->tables();

            $this->assertSame(1, Artisan::call('prytax:invoice:new', ['--client' => $name, '--hours' => ['1', '1'], '--yes' => true, '--locale' => 'en', '--no-interaction' => true]), $case);
            $output = trim(Artisan::output());
            $this->assertStringStartsWith('Make this invoice in the web app: ', $output, $case);
            $this->assertStringContainsString($reason, $output, $case);
            $this->assertSame($before, $this->tables(), $case);
        }
    }

    /**
     * Get the invoice a new one of the setup's contract repeats, read afresh.
     *
     * @return array<string, mixed>|null
     */
    private function templateOf(): ?array
    {
        return (new NewInvoice(TerminalSession::open(null), $this->profile))->template(['id' => $this->contract->id]);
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
