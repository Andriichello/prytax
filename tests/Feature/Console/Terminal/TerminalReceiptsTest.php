<?php

namespace Tests\Feature\Console\Terminal;

use Core\Models\AuditLog;
use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\SessionSource;
use PryTax\Console\Terminal\TerminalApi;
use PryTax\Console\Terminal\TerminalApp;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Enums\InvoiceStatus;
use PryTax\Models\Account;
use PryTax\Models\Integration;
use PryTax\Models\Invoice;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalReceiptsTest.
 *
 * The full-screen app's receipts (R4, design §4 "A receipt"), driven by keys through the fake terminal on the app's own
 * API and database: `p` on an invoice asks the receipt's form on the normal screen with what is left, today and the
 * invoice's account filled in, shows the API's preview (the NBU rate and its date, UAH, ЄП, ВЗ) and stores what the
 * web app's form stores (the receipt's row, the invoice marked paid), audited as the terminal's, then reads everything
 * again; `+` on the overview records one without an invoice (the API's virtual invoice) as the web app does, and fits
 * 60 columns; a preview the API refuses (a date ahead, no NBU rate yet, a declared quarter) puts its message under the
 * date and asks again, never the question; without changes allowed the keys are left out and say where an owner allows
 * them.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalReceiptsTest extends TestCase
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
     * Set up the test: a ФОП with a USD account, on 5 December 2026, in Ukrainian, the NBU's USD rate of the day cached.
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
        $this->cacheRates(['USD' => ['2026-12-05' => '42.1234']]);
    }

    /**
     * Test that `p` on an invoice asks its receipt with what is left, today and the only USD account filled in, shows
     * the preview's NBU rate and its date, UAH, ЄП and ВЗ, and that Enter stores the receipt the web app's form stores,
     * the invoice it pays marked paid on its date; audited as the terminal's; the invoice, its list and the overview
     * read again.
     *
     * @return void
     */
    public function testRecordsAReceiptOfTheInvoiceAsTheWebAppDoes(): void
    {
        $invoice = $this->createFrozenInvoice($this->profile, $this->account);
        $web = $this->asTheWebApp(fn () => $this->webReceipt([
            'invoice_id' => $invoice->id,
            'amount' => '3892.50',
            'client_fee_amount' => null,
            'received_to_account_id' => $this->account->id,
            'received_amount' => '3892.50',
            'received_at' => '2026-12-05',
            'nbu_rate' => null,
        ], $invoice->id));

        $app = $this->runApp(['2', Key::ENTER, 'p', Key::ENTER, Key::ENTER, Key::ENTER, 'q']);
        $form = Prompt::strippedContent();

        $this->assertSame($web, $this->rows());
        $payment = Payment::query()->withoutGlobalScopes()->sole();
        $this->assertSame(['3892.50', 'USD', '42.1234', '163965.33', '8198.27', '1639.65'], [$payment->amount, $payment->currency, $payment->nbu_rate, $payment->uah_amount, $payment->single_tax_uah, $payment->military_levy_uah]);
        $this->assertSame([InvoiceStatus::Paid, '2026-12-05'], [$invoice->refresh()->status, $invoice->paid_at->toDateString()]);
        $this->assertAuditedByTheTerminal($payment, 'created');

        $this->assertStringContainsString('Надходження за ' . $invoice->number, $form);
        $this->assertMatchesRegularExpression('/┌ Дата зарахування \(ДД\.ММ\.РРРР\) ─+┐\n │ 05\.12\.2026/u', $form);
        $this->assertMatchesRegularExpression('/┌ Сума, USD ─+┐\n │ 3892\.50/u', $form);
        $this->assertStringNotContainsString('┌ Рахунок', $form);
        $this->assertMatchesRegularExpression('/Курс НБУ\s+42\.1234 на 05\.12\.2026/u', $form);
        $this->assertMatchesRegularExpression('/У гривнях\s+163.965\.33 UAH/u', $form);
        $this->assertMatchesRegularExpression('/ЄП\s+8.198\.27 UAH/u', $form);
        $this->assertMatchesRegularExpression('/ВЗ\s+1.639\.65 UAH/u', $form);
        $this->assertMatchesRegularExpression('/Залишок\s+сплачено повністю: буде позначено сплаченим 05\.12\.2026/u', $form);

        $this->assertSame([TerminalApp::Invoice, $invoice->id], [$app->screen, $app->invoice]);
        $this->assertSame('paid', $app->invoiceDetails[$invoice->id]['status']);
        $this->assertSame('3892.50', $app->invoiceDetails[$invoice->id]['received']);
        $this->assertSame('163965.33', $app->overview['years'][0]['quarters'][0]['income']);
        // Said on the footer, wrapped onto its second line at 80 columns
        $this->assertMatchesRegularExpression('/● Записано надходження 3.892\.50 USD за 05\.12\.2026 \(163.965\.33 UAH\)\. Інвойс\s+' . preg_quote($invoice->number, '/') . ' сплачено\./u', Cells::strip($this->output->fetch()));
    }

    /**
     * Test that a receipt, which leaves part of the invoice, leaves it unpaid, the account chosen among two (the
     * invoice's chosen), the amount typed with a comma; and that the overview's figures are read again after it.
     *
     * @return void
     */
    public function testRecordsAPartOfTheInvoiceOnTheAccountChosen(): void
    {
        $invoice = $this->createFrozenInvoice($this->profile, $this->account);
        $other = $this->createAccount($this->profile, ['name' => 'Payoneer USD']);
        $keys = ['2', Key::ENTER, 'p', Key::ENTER, ...array_fill(0, 7, Key::BACKSPACE), ...str_split('1000,5'), Key::ENTER, Key::UP, Key::ENTER, Key::ENTER, 'q'];
        Prompt::fake($keys);
        $app = $this->app();
        $app->run();
        $form = Prompt::strippedContent();

        $payment = Payment::query()->withoutGlobalScopes()->sole();
        $this->assertSame(['1000.50', $other->id], [$payment->amount, $payment->received_to_account_id]);
        $this->assertSame(InvoiceStatus::Ready, $invoice->refresh()->status);
        // Asked among both, the invoice's account chosen at first
        $this->assertMatchesRegularExpression('/┌ Рахунок ─+┐\n │ › ● Wise USD +│\n │   ○ Payoneer USD +│/u', $form);
        $this->assertMatchesRegularExpression('/Залишок\s+2.892\.00 USD/u', $form);
        $this->assertSame('42144.46', $app->overview['years'][0]['quarters'][0]['income']);
    }

    /**
     * Test that `+` on the overview asks a receipt without an invoice (the only client and contract skipped, the month
     * before today's filled in), and stores what the web app's form stores: the receipt and its virtual invoice; at 60
     * columns nothing of the form is cut.
     *
     * @return void
     */
    public function testRecordsAReceiptWithoutAnInvoiceAsTheWebAppDoes(): void
    {
        [$client, $contract] = $this->createClientWithContract($this->profile);
        $web = $this->asTheWebApp(fn () => $this->webReceipt([
            'virtual_invoice' => ['client_id' => $client->id, 'contract_id' => $contract->id, 'period_start' => '2026-11-01', 'period_end' => '2026-11-30', 'notes' => null],
            'amount' => '1200.50',
            'client_fee_amount' => null,
            'received_to_account_id' => $this->account->id,
            'received_amount' => '1200.50',
            'received_at' => '2026-12-05',
            'nbu_rate' => null,
        ]));
        $keys = ['+', Key::ENTER, Key::ENTER, ...str_split('1200,50'), Key::ENTER, Key::ENTER, 'q'];
        Prompt::fake([]);
        Prompt::terminal()->shouldReceive('cols')->andReturn(60);
        Prompt::terminal()->shouldReceive('lines')->andReturn(15);
        Prompt::terminal()->shouldReceive('read')->andReturnUsing(function () use (&$keys) {
            return array_shift($keys);
        });
        $app = $this->app();
        $app->run();
        $form = Prompt::strippedContent();

        $this->assertSame($web, $this->rows());
        $invoice = Invoice::query()->withoutGlobalScopes()->sole();
        $this->assertSame(['virtual', InvoiceStatus::Paid, '1200.50'], [$invoice->source->value, $invoice->status, $invoice->total]);
        $this->assertStringContainsString('Надходження без інвойсу', $form);
        $this->assertMatchesRegularExpression('/┌ Місяць послуг \(ММ\.РРРР\) ─+┐\n │ 11\.2026/u', $form);
        $this->assertMatchesRegularExpression('/За що\s+Brightline Labs LLC · /u', $form);
        $this->assertSame(TerminalApp::Overview, $app->screen);

        foreach (explode("\n", $form) as $line) {
            $this->assertLessThanOrEqual(60, mb_strwidth($line), $line);
            $this->assertStringNotContainsString('…', $line);
        }
    }

    /**
     * Test that a preview the API refuses (a date ahead, then no NBU rate for the date yet) puts its message under the
     * date and asks the form again with what was typed, never the question; a date it takes then is recorded.
     *
     * @return void
     */
    public function testAsksAgainWhereThePreviewIsRefused(): void
    {
        Http::fake(['bank.gov.ua/*' => Http::response('[]')]);
        $invoice = $this->createFrozenInvoice($this->profile, $this->account);
        $date = fn (string $typed) => [...array_fill(0, 10, Key::BACKSPACE), ...str_split($typed), Key::ENTER];
        $keys = ['2', Key::ENTER, 'p', ...$date('09.12.2026'), Key::ENTER, ...$date('01.12.2026'), Key::ENTER, ...$date('05.12.2026'), Key::ENTER, Key::ENTER, 'q'];
        $this->runApp($keys);
        $form = Prompt::strippedContent();

        $this->assertMatchesRegularExpression('/│ 09\.12\.2026 +│\n └─+┘\n  ⚠ [^\n]+/u', $form);
        $this->assertMatchesRegularExpression('/│ 01\.12\.2026 +│\n └─+┘\n  ⚠ [^\n]*(01\.12\.2026|USD)/u', $form);
        // The question asked once: once the preview took the date
        $this->assertSame(1, substr_count($form, '● Записати / ○ Ні'));
        $this->assertSame('2026-12-05', Payment::query()->withoutGlobalScopes()->sole()->received_at->toDateString());
        $this->assertSame(InvoiceStatus::Paid, $invoice->refresh()->status);
    }

    /**
     * Test that a receipt in a declared quarter is refused under the date (the web app asks for a correction's note),
     * and that leaving the form then writes nothing and comes back to the invoice.
     *
     * @return void
     */
    public function testRefusesADeclaredQuarterAndWritesNothingWhenLeft(): void
    {
        $invoice = $this->createFrozenInvoice($this->profile, $this->account);
        $this->declareQuarter($this->profile, 2026, 4);
        $before = $this->rows();
        $app = $this->runApp(['2', Key::ENTER, 'p', Key::ENTER, Key::ENTER, Key::ESCAPE, 'q']);
        $form = Prompt::strippedContent();

        $this->assertStringContainsString('IV кв. 2026 задекларовано', $form);
        $this->assertStringNotContainsString('Записати надходження?', $form);
        $this->assertSame($before, $this->rows());
        $this->assertSame([TerminalApp::Invoice, $invoice->id], [$app->screen, $app->invoice]);
    }

    /**
     * Test that without changes allowed `p` and `+` are left out of the footers and pressing them says where an owner
     * allows changes, nothing written; and that they show with changes allowed.
     *
     * @return void
     */
    public function testShowsTheKeysOnlyWithChangesAllowed(): void
    {
        $this->createFrozenInvoice($this->profile, $this->account);
        $before = $this->rows();

        $this->assertSame('! ' . trans('terminal.errors.read_only'), $this->footerAfter(['+'], writes: false));
        $this->assertSame('! ' . trans('terminal.errors.read_only'), $this->footerAfter(['2', Key::ENTER, 'p'], writes: false));
        $output = Cells::strip($this->output->fetch());
        $this->assertStringNotContainsString('+ надходження', $output);
        $this->assertStringNotContainsString('p надходження', $output);
        $this->assertSame($before, $this->rows());

        $this->runApp(['2', Key::ENTER, 'q']);
        $output = Cells::strip($this->output->fetch());
        $this->assertStringContainsString('+ надходження', $output);
        $this->assertStringContainsString('p надходження', $output);
    }

    /**
     * Run the callback as the web app's requests, as the owner, and get the rows they leave; then roll them back.
     *
     * @param callable(): void $requests
     *
     * @return array<string, mixed>
     */
    private function asTheWebApp(callable $requests): array
    {
        DB::beginTransaction();

        try {
            $this->actingAs($this->owner);
            $requests();

            return $this->rows();
        } finally {
            DB::rollBack();
            // The API takes the owner's language for its request
            App::setLocale('uk');
        }
    }

    /**
     * Save a receipt as the web app's form does (`POST payments` with an `Idempotency-Key`), and mark the invoice paid
     * after, where it pays it, as the form does by default.
     *
     * @param array<string, mixed> $body
     * @param int|null $invoice
     *
     * @return void
     */
    private function webReceipt(array $body, ?int $invoice = null): void
    {
        $this->postJson($this->profilePath($this->profile, 'payments/preview'), [...$body, 'payment_id' => null])->assertOk();
        $saved = $this->postJson($this->profilePath($this->profile, 'payments'), [...$body, 'correction_note' => null], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated();

        if ($invoice !== null && $saved->json('meta.invoice.covers_total') && $saved->json('meta.invoice.status') !== 'paid') {
            $this->postJson($this->profilePath($this->profile, "invoices/$invoice/pay"), ['paid_at' => $body['received_at']])->assertOk();
        }
    }

    /**
     * Get the rows a receipt changes: the receipts and the invoices, without their ids and the moments they were
     * written at.
     *
     * @return array<string, mixed>
     */
    private function rows(): array
    {
        $row = fn (object $row) => Arr::except((array) $row, ['id', 'created_at', 'updated_at']);

        return [
            'payments' => DB::table('payments')->orderBy('id')->get()->map($row)->all(),
            'invoices' => DB::table('invoices')->orderBy('id')->get()->map($row)->all(),
        ];
    }

    /**
     * Run the app on the keys, at 80×24, through the terminal's integration (changes allowed unless asked not to).
     *
     * @param list<string> $keys
     * @param bool $writes
     *
     * @return TerminalApp
     */
    private function runApp(array $keys, bool $writes = true): TerminalApp
    {
        Prompt::fake($keys);
        $app = $this->app($writes);
        $app->run();

        return $app;
    }

    /**
     * Get the app on the ФОП, on the faked terminal, through a session of the terminal's integration.
     *
     * @param bool $writes
     *
     * @return TerminalApp
     */
    private function app(bool $writes = true): TerminalApp
    {
        $integration = Integration::query()->withoutGlobalScopes()->where('organization_id', $this->profile->organization_id)->where('kind', Integration::TERMINAL)->first()
            ?? $this->turnTerminalOn($this->owner, $writes);
        $integration->forceFill(['writes_enabled_at' => $writes ? now() : null, 'writes_enabled_by_user_id' => $writes ? $this->owner->id : null])->save();

        return new TerminalApp(new SessionSource(new TerminalSession($this->owner, $integration->refresh())), Prompt::terminal(), $this->output, $this->profile->id, 'auto', false, ['TERM' => 'xterm-256color']);
    }

    /**
     * Run the app on the keys, and get the footer's message as it is drawn after the last of them; then `q` quits.
     *
     * @param list<string> $keys
     * @param bool $writes
     *
     * @return string
     */
    private function footerAfter(array $keys, bool $writes = true): string
    {
        Prompt::fake([]);
        $app = $this->app($writes);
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

    /**
     * Assert that the model's audit entry of the event names the terminal as its user agent, and the owner as its
     * causer.
     *
     * @param Payment $payment
     * @param string $event
     *
     * @return void
     */
    private function assertAuditedByTheTerminal(Payment $payment, string $event): void
    {
        $entry = AuditLog::query()->withoutGlobalScopes()
            ->where('subject_type', $payment->getMorphClass())
            ->where('subject_id', $payment->id)
            ->where('event', $event)
            ->latest('id')
            ->first();

        $this->assertNotNull($entry, "No $event entry.");
        $this->assertSame($this->owner->id, (int) $entry->causer_id);
        $this->assertSame(TerminalApi::USER_AGENT, $entry->metadata['user_agent']);
    }
}
