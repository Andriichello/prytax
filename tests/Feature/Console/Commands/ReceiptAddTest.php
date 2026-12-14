<?php

namespace Tests\Feature\Console\Commands;

use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Console\Terminal\NewReceipt;
use PryTax\Console\Terminal\NewReceiptForm;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Enums\InvoiceStatus;
use PryTax\Models\Account;
use PryTax\Models\Client;
use PryTax\Models\Contract;
use PryTax\Models\Integration;
use PryTax\Models\Invoice;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class ReceiptAddTest.
 *
 * `prytax:receipt:add`: without a terminal and without `--yes` it prints the API's preview (the NBU rate, UAH, ЄП, ВЗ)
 * and writes nothing (exit 1, saying so); with it a receipt of an invoice lands as the web app's form records it (what
 * is left, today and the invoice's account by default), the invoice it pays marked paid; one without an invoice
 * (client, contract and account by part of a name, `--period`, `--date`, an amount with a comma) lands with its
 * virtual invoice; `--json` prints the receipt on one line; a preview the API refuses exits 1 with its message after
 * the option it is of, nothing written; so do an invoice that takes no receipt, options that contradict each other and
 * a write without changes allowed. On a terminal the form asks only what the options don't give.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Commands
 */
class ReceiptAddTest extends TestCase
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
     * A frozen invoice of 3 892.50 USD, paid to the account.
     *
     * @var Invoice
     */
    private Invoice $invoice;

    /**
     * Set up the test: a ФОП with a USD account and a frozen invoice, on 5 December 2026, in Ukrainian, the NBU's USD
     * rates of 1 and 5 December cached, the terminal on with changes allowed.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake((string) config('api-core.files.disk'));
        $this->travelTo('2026-12-05 10:00:00');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $this->owner = $this->userOf($this->profile->organization);
        $this->owner->forceFill(['locale' => 'uk'])->save();
        $this->account = $this->createAccount($this->profile);
        $this->invoice = $this->createFrozenInvoice($this->profile, $this->account);
        $this->cacheRates(['USD' => ['2026-12-05' => '42.1234', '2026-12-01' => '42.0000']]);
        $this->turnTerminalOn($this->owner, writes: true);
    }

    /**
     * Test that without a terminal and without `--yes` the preview's summary is printed, nothing is written, and the
     * command fails saying so.
     *
     * @return void
     */
    public function testPrintsThePreviewAndWritesNothingWithoutYes(): void
    {
        $before = $this->rows();

        $code = Artisan::call('prytax:receipt:add', ['--invoice' => strtolower((string) $this->invoice->number), '--no-interaction' => true]);
        $output = Artisan::output();

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/Сума\s+3.892\.50 USD/u', $output);
        $this->assertMatchesRegularExpression('/Курс НБУ\s+42\.1234 на 05\.12\.2026/u', $output);
        $this->assertMatchesRegularExpression('/У гривнях\s+163.965\.33 UAH/u', $output);
        $this->assertMatchesRegularExpression('/ЄП\s+8.198\.27 UAH/u', $output);
        $this->assertMatchesRegularExpression('/ВЗ\s+1.639\.65 UAH/u', $output);
        $this->assertStringContainsString(trans('terminal.errors.needs_yes', [], 'uk'), $output);
        $this->assertSame($before, $this->rows());
    }

    /**
     * Test that a receipt for more than is left of the invoice, which the API allows, says by how much in its summary
     * rather than reading as a plain payment in full.
     *
     * @return void
     */
    public function testSaysHowMuchMoreThanWasLeftAReceiptIs(): void
    {
        $code = Artisan::call('prytax:receipt:add', ['--invoice' => $this->invoice->number, '--amount' => '4000.00', '--no-interaction' => true]);
        $output = str_replace("\u{202F}", ' ', Artisan::output());

        $this->assertSame(1, $code);
        $this->assertMatchesRegularExpression('/Залишок\s+сплачено повністю, на 107\.50 USD більше за залишок: буде позначено сплаченим 05\.12\.2026/u', $output);

        Artisan::call('prytax:receipt:add', ['--invoice' => $this->invoice->number, '--amount' => '3892.50', '--no-interaction' => true]);
        $this->assertMatchesRegularExpression('/Залишок\s+сплачено повністю: буде позначено сплаченим 05\.12\.2026/u', Artisan::output());
    }

    /**
     * Test that with `--yes` the receipt of the invoice lands as the web app's form records it (what is left, today,
     * the invoice's account), and the invoice it pays is marked paid on its date.
     *
     * @return void
     */
    public function testRecordsTheInvoicesReceiptAsTheWebAppDoes(): void
    {
        $web = $this->asTheWebApp([
            'invoice_id' => $this->invoice->id,
            'amount' => '3892.50',
            'client_fee_amount' => null,
            'received_to_account_id' => $this->account->id,
            'received_amount' => '3892.50',
            'received_at' => '2026-12-05',
            'nbu_rate' => null,
        ], $this->invoice->id);

        $code = Artisan::call('prytax:receipt:add', ['--invoice' => (string) $this->invoice->id, '--yes' => true, '--no-interaction' => true]);
        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertSame($web, $this->rows());
        $this->assertSame([InvoiceStatus::Paid, '2026-12-05'], [$this->invoice->refresh()->status, $this->invoice->paid_at->toDateString()]);
        $this->assertStringContainsString('Інвойс ' . $this->invoice->number . ' сплачено.', $output);
    }

    /**
     * Test that a receipt without an invoice (client, contract and account by part of a name, the month, the date and
     * an amount with a comma) lands with its virtual invoice as the web app's form records it, and `--json` prints the
     * receipt on one line.
     *
     * @return void
     */
    public function testRecordsAReceiptWithoutAnInvoiceAndPrintsItAsJson(): void
    {
        [$client, $contract] = $this->createClientWithContract($this->profile, ['name' => 'Nordwave GmbH', 'abbreviation' => 'NW']);
        $web = $this->asTheWebApp([
            'virtual_invoice' => ['client_id' => $client->id, 'contract_id' => $contract->id, 'period_start' => '2026-10-01', 'period_end' => '2026-10-31', 'notes' => null],
            'amount' => '1200.50',
            'client_fee_amount' => null,
            'received_to_account_id' => $this->account->id,
            'received_amount' => '1200.50',
            'received_at' => '2026-12-01',
            'nbu_rate' => null,
        ]);

        $code = Artisan::call('prytax:receipt:add', [
            '--client' => 'nordwave',
            '--contract' => (string) $contract->id,
            '--period' => '10.2026',
            '--date' => '01.12.2026',
            '--amount' => '1 200,50',
            '--account' => 'wise',
            '--yes' => true,
            '--json' => true,
        ]);
        $output = Artisan::output();

        $this->assertSame(0, $code, $output);
        $this->assertSame($web, $this->rows());
        $this->assertSame(1, substr_count(trim($output), "\n") + 1);
        $data = json_decode($output, true);
        $this->assertSame(['1200.50', '2026-12-01', '42.0000'], [$data['amount'], $data['received_at'], $data['nbu_rate']]);
    }

    /**
     * Test that a preview the API refuses (no NBU rate for the date yet) exits 1 with its message after `--date`, and
     * that an invoice which takes no receipt, an invoice beside a contract, a receipt without an invoice and without an
     * amount, and a write without changes allowed are refused; nothing written.
     *
     * @return void
     */
    public function testRefusesAndWritesNothing(): void
    {
        Http::fake(['bank.gov.ua/*' => Http::response('[]')]);
        $before = $this->rows();
        $refused = function (array $options, string $expected): void {
            $code = Artisan::call('prytax:receipt:add', [...$options, '--yes' => true, '--no-interaction' => true]);
            $output = Artisan::output();

            $this->assertSame(1, $code, $output);
            $this->assertStringContainsString($expected, $output);
        };

        $refused(['--invoice' => $this->invoice->number, '--date' => '2026-12-02'], '--date: ');
        // A date after today, even the day ahead the API would take, is refused by the terminal itself
        $refused(['--invoice' => $this->invoice->number, '--date' => '2026-12-09'], '«2026-12-09» — пізніше за сьогодні, 05.12.2026');
        $refused(['--invoice' => $this->invoice->number, '--date' => '2026-12-06'], '«2026-12-06» — пізніше за сьогодні, 05.12.2026');
        $refused(['--invoice' => $this->invoice->number, '--client' => 'Bright'], trans('terminal.errors.invoice_or_contract', [], 'uk'));
        $refused(['--client' => 'Bright'], trans('terminal.errors.need_receipt_amount', [], 'uk'));
        $refused(['--invoice' => $this->invoice->number, '--account' => 'payoneer'], 'Немає активного рахунку в USD з назвою «payoneer»');

        // Paid in full by a receipt: nothing left to receive
        $this->recordReceipt($this->profile, $this->invoice, $this->account, ['received_at' => '2026-12-05']);
        $paidBefore = $this->rows();
        $refused(['--invoice' => $this->invoice->number], 'Надходжень не приймає ' . $this->invoice->number);
        $this->assertSame($paidBefore, $this->rows());
        DB::table('payments')->delete();

        Integration::of($this->profile->organization_id, Integration::TERMINAL)->forceFill(['writes_enabled_at' => null])->save();
        $refused(['--invoice' => $this->invoice->number], trans('terminal.errors.read_only', [], 'uk'));
        $this->assertSame($before['invoices'], $this->rows()['invoices']);
        $this->assertSame([], $this->rows()['payments']);
    }

    /**
     * Test that on a terminal the form asks only what the options don't give: with the invoice and the amount given,
     * only the date and the question.
     *
     * @return void
     */
    public function testTheFormAsksOnlyWhatTheOptionsDontGive(): void
    {
        App::setLocale('uk');
        $session = new TerminalSession($this->owner, Integration::of($this->profile->organization_id, Integration::TERMINAL));
        $receipts = new NewReceipt($session, $this->profile);
        $given = ['invoice' => $receipts->invoice((string) $this->invoice->number), 'amount' => '100'];
        Prompt::fake([Key::ENTER, Key::ENTER]);

        [, $answer] = FormPrompts::run(fn () => (new NewReceiptForm($receipts, $given))->run());
        $form = Prompt::strippedContent();

        $this->assertSame(201, $answer->status);
        $this->assertSame('100.00', Payment::query()->withoutGlobalScopes()->sole()->amount);
        $this->assertStringContainsString('Дата зарахування', $form);
        $this->assertStringNotContainsString('┌ Сума', $form);
    }

    /**
     * Test that on the form a date after today (here tomorrow, which the API would take) is refused in place, saying
     * so, and the receipt is recorded on the date typed then.
     *
     * @return void
     */
    public function testTheFormRefusesADateAfterTodayInPlace(): void
    {
        App::setLocale('uk');
        $session = new TerminalSession($this->owner, Integration::of($this->profile->organization_id, Integration::TERMINAL));
        $receipts = new NewReceipt($session, $this->profile);
        $given = ['invoice' => $receipts->invoice((string) $this->invoice->number), 'amount' => '100'];
        $clear = array_fill(0, 10, Key::BACKSPACE);
        Prompt::fake([...$clear, ...str_split('06.12.2026'), Key::ENTER, ...$clear, ...str_split('01.12.2026'), Key::ENTER, Key::ENTER]);

        [, $answer] = FormPrompts::run(fn () => (new NewReceiptForm($receipts, $given))->run());

        $this->assertSame(201, $answer->status);
        $this->assertStringContainsString('Дата — не пізніше за сьогодні, 05.12.2026', Prompt::strippedContent());
        $this->assertSame('2026-12-01', Payment::query()->withoutGlobalScopes()->sole()->received_at->toDateString());
    }

    /**
     * Record the receipt as the web app's requests do, as the owner (the preview, the save with an `Idempotency-Key`,
     * the invoice it pays marked paid), and get the rows they leave; then roll them back.
     *
     * @param array<string, mixed> $body
     * @param int|null $invoice
     *
     * @return array<string, mixed>
     */
    private function asTheWebApp(array $body, ?int $invoice = null): array
    {
        DB::beginTransaction();

        try {
            $this->actingAs($this->owner);
            $this->postJson($this->profilePath($this->profile, 'payments/preview'), [...$body, 'payment_id' => null])->assertOk();
            $saved = $this->postJson($this->profilePath($this->profile, 'payments'), [...$body, 'correction_note' => null], ['Idempotency-Key' => 'web-' . uniqid()])->assertCreated();

            if ($invoice !== null && $saved->json('meta.invoice.covers_total') && $saved->json('meta.invoice.status') !== 'paid') {
                $this->postJson($this->profilePath($this->profile, "invoices/$invoice/pay"), ['paid_at' => $body['received_at']])->assertOk();
            }

            return $this->rows();
        } finally {
            DB::rollBack();
        }
    }

    /**
     * Get the rows a receipt changes: the receipts and the invoices, without their ids and the moments they were
     * written at; and the clients and contracts counted.
     *
     * @return array<string, mixed>
     */
    private function rows(): array
    {
        $row = fn (object $row) => Arr::except((array) $row, ['id', 'created_at', 'updated_at']);

        return [
            'payments' => DB::table('payments')->orderBy('id')->get()->map($row)->all(),
            'invoices' => DB::table('invoices')->orderBy('id')->get()->map($row)->all(),
            'clients' => Client::query()->withoutGlobalScopes()->count(),
            'contracts' => Contract::query()->withoutGlobalScopes()->count(),
        ];
    }
}
