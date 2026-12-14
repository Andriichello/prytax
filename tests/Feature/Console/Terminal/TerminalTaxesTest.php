<?php

namespace Tests\Feature\Console\Terminal;

use Core\Models\AuditLog;
use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\QuarterScreen;
use PryTax\Console\Terminal\QuarterTaxes;
use PryTax\Console\Terminal\SessionSource;
use PryTax\Console\Terminal\TerminalApi;
use PryTax\Console\Terminal\TerminalApp;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Enums\TaxPaymentStatus;
use PryTax\Models\Account;
use PryTax\Models\Integration;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;
use PryTax\Models\TaxPeriod;
use PryTax\Services\Taxes\DeadlineScheduler;
use PryTax\Services\Taxes\EsvObligationScheduler;
use PryTax\Services\Taxes\TaxPaymentRecorder;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalTaxesTest.
 *
 * The full-screen app's taxes and declaration on a quarter (R4, design §4 "Taxes on the quarter screen"), driven by
 * keys through the fake terminal on the app's own API and database: Tab moves the tax lines' cursor; `p` stores the
 * payment the web app's form stores (a receipt's ЄП, a month's ЄСВ, a sent payment confirmed paid), from the primary
 * account taxes are paid from (or the one chosen where several are listed, none primary), audited as the terminal's;
 * `u` deletes a payment as the web app does; `P` pays every unpaid line after its summary and stops at the first
 * refusal, saying how many were recorded; `D` marks the declaration submitted, which locks the quarter; after each the
 * quarter's and the overview's figures are the API's and `prytax:declaration --json`'s; a foreign-currency account, a
 * range, and changes not allowed write nothing and say why.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalTaxesTest extends TestCase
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
     * Its UAH account, the primary one taxes are paid from.
     *
     * @var Account
     */
    private Account $account;

    /**
     * Its receipt of III кв. 2026: 1 000.00 USD at 41.0000 on 12.08.2026 (ЄП 2 050.00, ВЗ 410.00).
     *
     * @var Payment
     */
    private Payment $receipt;

    /**
     * The app's output.
     *
     * @var BufferedOutput
     */
    private BufferedOutput $output;

    /**
     * Set up the test: on 5 December 2026, in Ukrainian, a ФОП with a receipt in III кв. 2026 (so its lines are, in
     * order: ЄСВ of July and August, the receipt's ЄП and ВЗ, ЄСВ of September, all unpaid), and a UAH account taxes
     * are paid from, primary.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        $this->travelTo('2026-12-05 10:00:00');
        App::setLocale('uk');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $this->owner = $this->userOf($this->profile->organization);
        $this->account = $this->createAccount($this->profile, ['name' => 'ПриватБанк ФОП', 'kind' => 'fop_bank', 'currency' => 'UAH']);
        $this->inProfile($this->profile, fn () => $this->profile->updateSettings(['taxes.payment_account_ids' => [$this->account->id], 'taxes.default_account_id' => $this->account->id]));
        $this->receipt = $this->inProfile($this->profile, fn () => Payment::factory()->create(['profile_id' => $this->profile->id, 'received_at' => '2026-08-12']));
        $this->output = new BufferedOutput(decorated: false);
    }

    /**
     * Test that Tab moves the cursor to the receipt's ЄП, that `p` asks it paid with today filled in and the primary
     * account named, and that Enter stores the payment the web app's form stores; audited as the terminal's; the
     * quarter read again, its line paid, the cursor on the next unpaid one.
     *
     * @return void
     */
    public function testPaysTheCursorsLineAsTheWebAppDoes(): void
    {
        $web = $this->asTheWebApp(fn () => $this->postJson($this->profilePath($this->profile, 'tax-payments'), [
            'tax_type' => 'single_tax',
            'payment_id' => $this->receipt->id,
            'status' => 'paid',
            'paid_at' => '2026-12-05',
            'paid_from_account_id' => $this->account->id,
            'original_amount' => null,
            'reference' => null,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated());

        $question = '';
        $app = $this->runApp([...$this->toQuarter(), Key::TAB, Key::TAB, 'p'], function (TerminalApp $app) use (&$question) {
            $question = $this->footer($app);

            return Key::ENTER;
        });

        $this->assertSame($web, $this->rows());
        $payment = TaxPayment::query()->withoutGlobalScopes()->sole();
        $this->assertSame(['single_tax', '2050.00', TaxPaymentStatus::Paid, '2026-12-05', $this->account->id], [$payment->tax_type->value, $payment->amount, $payment->status, $payment->paid_at->toDateString(), $payment->paid_from_account_id]);
        $this->assertAuditedByTheTerminal($payment, 'created');
        $this->assertMatchesRegularExpression('/\? Записати сплату: ЄП 2.050\.00 з надходження 12\.08\.2026 .+, з рахунку ПриватБанк ФОП\. Дата сплати: 05\.12\.2026/u', $question);

        $lines = QuarterScreen::taxLinesOf($app->openedQuarters() ?? []);
        $this->assertSame([TerminalApp::Quarter, 2], [$app->screen, $app->taxLine]);
        $this->assertSame(['unpaid', 'military_levy'], [$lines[2]['status'], $lines[2]['tax_type']]);
        $this->assertSame(['paid', 'single_tax', $payment->id], [$lines[4]['status'], $lines[4]['tax_type'], $lines[4]['tax_payment_id']]);
        $this->assertStringContainsString('● Сплачено: ЄП 2 050.00', str_replace("\u{202F}", ' ', Cells::strip($this->output->fetch())));
    }

    /**
     * Test that a month's ЄСВ is paid with what it still owes, as the web app's form fills it in, and that a sent
     * payment is confirmed paid on the date typed, keeping its account, as the web app's edit does.
     *
     * @return void
     */
    public function testPaysAMonthsEsvAndConfirmsASentPayment(): void
    {
        $owed = $this->inProfile($this->profile, fn () => app(EsvObligationScheduler::class)->ensureYear($this->profile, 2026)->get(7)->amount_due);
        $web = $this->asTheWebApp(fn () => $this->postJson($this->profilePath($this->profile, 'tax-payments'), [
            'tax_type' => 'social_contribution',
            'period_year' => 2026,
            'period_month' => 7,
            'amount' => $owed,
            'status' => 'paid',
            'paid_at' => '2026-12-05',
            'paid_from_account_id' => $this->account->id,
            'original_amount' => null,
            'reference' => null,
        ], ['Idempotency-Key' => (string) Str::uuid()])->assertCreated());

        $this->runApp([...$this->toQuarter(), 'p', Key::ENTER]);

        $this->assertSame($web, $this->rows());

        // A sent payment of the receipt's ВЗ, confirmed paid on 01.12.2026
        $sent = $this->record(['tax_type' => 'military_levy', 'allocation' => 'payment', 'payment_id' => $this->receipt->id, 'status' => 'sent', 'paid_at' => '2026-11-18', 'paid_from_account_id' => $this->account->id]);
        $line = fn (TerminalApp $app) => array_search($sent->id, array_column(QuarterScreen::taxLinesOf($app->openedQuarters() ?? []), 'tax_payment_id'), true);
        $keys = [...$this->toQuarter()];
        $app = $this->app();
        $this->feed($app, $keys, function (TerminalApp $app) use ($line) {
            $app->taxLine = $line($app);

            return ['p', Key::CTRL_U, ...str_split('01.12.2026'), Key::ENTER];
        });

        $sent->refresh();
        $this->assertSame([TaxPaymentStatus::Paid, '2026-12-01', $this->account->id, '410.00'], [$sent->status, $sent->paid_at->toDateString(), $sent->paid_from_account_id, $sent->amount]);
        $this->assertAuditedByTheTerminal($sent, 'updated');
    }

    /**
     * Test that `u` on a paid line asks, naming it, and deletes the payment as the web app's «Видалити платіж» does;
     * the line is unpaid again.
     *
     * @return void
     */
    public function testUndoesAPaymentAsTheWebAppDoes(): void
    {
        $paid = $this->record(['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $this->receipt->id, 'status' => 'paid', 'paid_at' => '2026-11-12', 'paid_from_account_id' => $this->account->id]);
        $web = $this->asTheWebApp(fn () => $this->deleteJson($this->profilePath($this->profile, "tax-payments/{$paid->id}"))->assertSuccessful());
        $question = '';
        $app = $this->app();
        $this->feed($app, $this->toQuarter(), function (TerminalApp $app) use ($paid, &$question) {
            $app->taxLine = array_search($paid->id, array_column(QuarterScreen::taxLinesOf($app->openedQuarters() ?? []), 'tax_payment_id'), true);
            $app->handle('u');
            $question = $this->footer($app);

            return [Key::ENTER];
        });

        $this->assertSame($web, $this->rows());
        $this->assertSame(0, TaxPayment::query()->withoutGlobalScopes()->count());
        $this->assertMatchesRegularExpression('/\? Скасувати сплату ЄП 2.050\.00 з надходження 12\.08\.2026 .+ \(сплачено 12\.11\.2026\)\? Платіж буде видалено\./u', $question);
        $this->assertSame(['unpaid'], array_values(array_unique(array_column(QuarterScreen::taxLinesOf($app->openedQuarters() ?? []), 'status'))));
    }

    /**
     * Test that `P` asks every unpaid line of the quarter paid with how many and the sums per tax, records each as the
     * web app would, and that the quarter's and the overview's figures are then the API's and
     * `prytax:declaration --json`'s: nothing left to pay of ЄП and ВЗ, every line paid.
     *
     * @return void
     */
    public function testPaysEveryUnpaidLineAndTheFiguresFollow(): void
    {
        $question = '';
        $app = $this->app();
        $this->feed($app, $this->toQuarter(), function (TerminalApp $app) use (&$question) {
            $app->handle('P');
            $question = $this->footer($app);

            return [Key::ENTER];
        });

        $this->assertSame(5, TaxPayment::query()->withoutGlobalScopes()->where('status', 'paid')->count());
        $this->assertMatchesRegularExpression('/Записати сплату всіх несплачених рядків за III кв\. 2026 \(5\): ЄП 2.050\.00, ВЗ 410\.00, ЄСВ [\d .\x{202F}]+, з рахунку ПриватБанк ФОП\. Дата сплати: 05\.12\.2026/u', $question);
        $this->assertStringContainsString('Сплачено рядків: 5', Cells::strip($this->output->fetch()));

        $quarter = $app->openedQuarters()[0];
        $this->assertSame(['paid'], array_values(array_unique(array_column($quarter['taxes'], 'status'))));
        Artisan::call('prytax:declaration', ['period' => '2026Q3', '--json' => true]);
        $declared = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);
        $this->actingAs($this->owner);
        $api = $this->getJson($this->profilePath($this->profile, 'declarations/2026/3'))->assertOk()->json('data');

        $this->assertSame($declared['remaining'], $quarter['remaining']);
        $this->assertSame($api['remaining'], $quarter['remaining']);
        $this->assertSame($declared['taxes'], $quarter['taxes']);
        $this->assertSame('0.00', $quarter['remaining']['single_tax']['to_pay']);
        $this->assertSame('0.00', $quarter['remaining']['military_levy']['to_pay']);

        $overview = collect($app->overview['years'][0]['quarters'])->firstWhere('quarter', 3);
        $reconciled = collect($this->getJson($this->profilePath($this->profile, 'taxes/2026') . '?tax_type=single_tax')->assertOk()->json('data.quarters'))->firstWhere('quarter', 3);
        $this->assertSame([$reconciled['paid'], $reconciled['balance']], [$overview['taxes']['single_tax']['paid'], $overview['taxes']['single_tax']['balance']]);
        $this->assertSame('2050.00', $overview['taxes']['single_tax']['paid']);
    }

    /**
     * Test that `P` says what it leaves out (a sent payment: how many, its sum, confirmed with `p` on its line) before,
     * and what is still to pay for the quarter, as its declaration says, after.
     *
     * @return void
     */
    public function testPaysEveryUnpaidLineSayingWhatItLeavesOutAndWhatIsLeft(): void
    {
        $this->record(['tax_type' => 'military_levy', 'allocation' => 'payment', 'payment_id' => $this->receipt->id, 'status' => 'sent', 'paid_at' => '2026-11-18']);
        $question = '';
        $app = $this->app();
        $this->feed($app, $this->toQuarter(), function (TerminalApp $app) use (&$question) {
            $app->handle('P');
            $question = $this->footer($app);

            return [Key::ENTER];
        });
        $done = str_replace("\u{202F}", ' ', preg_replace('/\s+/u', ' ', Cells::strip($this->output->fetch())));

        $this->assertSame(4, TaxPayment::query()->withoutGlobalScopes()->where('status', 'paid')->count());
        $this->assertStringContainsString('(4): ЄП 2 050.00, ЄСВ', $question);
        $this->assertStringContainsString('Надіслані платежі не входять (1: ВЗ 410.00): кожен підтверджують клавішею p на його рядку. Дата сплати:', $question);
        Artisan::call('prytax:declaration', ['period' => '2026Q3', '--json' => true]);
        $toPay = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR)['to_pay'];
        $this->assertStringContainsString('Сплачено рядків: 4', $done);
        $this->assertStringContainsString('До сплати за III кв. 2026 лишається ' . number_format((float) $toPay, 2, '.', ' '), $done);
    }

    /**
     * Test that `P` stops at the first refusal (a line paid elsewhere meanwhile), says how many were recorded and
     * which was refused with the API's message, and reads the quarter again.
     *
     * @return void
     */
    public function testStopsAtTheFirstRefusal(): void
    {
        $app = $this->app();
        $this->feed($app, $this->toQuarter(), function () {
            // The receipt's ЄП paid elsewhere after the quarter was read: its line is the third
            $this->record(['tax_type' => 'single_tax', 'allocation' => 'payment', 'payment_id' => $this->receipt->id, 'status' => 'paid', 'paid_at' => '2026-12-01']);

            return ['P', Key::ENTER];
        });

        $this->assertSame(3, TaxPayment::query()->withoutGlobalScopes()->count());
        $footer = str_replace("\u{202F}", ' ', preg_replace('/\s+/u', ' ', Cells::strip($this->output->fetch())));
        $this->assertStringContainsString('! Сплачено 2 з 5; не сплачено ЄП 2 050.00 з надходження 12.08.2026', $footer);
        $this->assertStringContainsString(trans('This tax of the receipt is paid already: change that payment instead.'), $footer);
        $this->assertSame(['military_levy', 'social_contribution'], array_column(QuarterTaxes::unpaid($app->openedQuarters()[0]), 'tax_type'));
    }

    /**
     * Test that `D` asks the declaration submitted, saying the quarter locks and that the mark can't be taken back,
     * takes only `y` (Enter says so and writes nothing), and stores what the API's PATCH stores: submitted on the
     * date, locked; the quarter read again says «подана 05.12.2026», `D` is left out, and pressing it says a submitted
     * declaration isn't taken back.
     *
     * @return void
     */
    public function testFilesTheDeclarationAndTheQuarterLocks(): void
    {
        $period = $this->inProfile($this->profile, fn () => app(DeadlineScheduler::class)->ensure($this->profile, 2026, 3));
        $web = $this->asTheWebApp(fn () => $this->patchJson($this->profilePath($this->profile, "tax-periods/{$period->id}"), ['declaration_status' => 'submitted', 'declaration_submitted_at' => '2026-12-05'])->assertOk(), 'tax_periods', $period->id);
        $question = '';
        $afterEnter = '';
        $app = $this->app();
        $this->feed($app, $this->toQuarter(), function (TerminalApp $app) use (&$question, &$afterEnter, $period) {
            $app->handle('D');
            $question = $this->footer($app);
            // Enter doesn't do it: it can't be taken back, so only `y` does
            $app->handle(Key::ENTER);
            $afterEnter = $this->footer($app);
            $this->assertSame('none', TaxPeriod::query()->withoutGlobalScopes()->findOrFail($period->id)->declaration_status->value);
            $this->assertNotNull($app->question);

            return ['y', 'D'];
        });

        $this->assertSame($web, $this->rows('tax_periods', $period->id));
        $period = TaxPeriod::query()->withoutGlobalScopes()->findOrFail($period->id);
        $this->assertSame(['submitted', '2026-12-05'], [$period->declaration_status->value, $period->declaration_submitted_at->toDateString()]);
        $this->assertNotNull($period->locked_at);
        $this->assertStringContainsString('Декларацію за III кв. 2026 подано? Квартал закриється', $question);
        $this->assertStringContainsString('позначку потім не зняти', $question);
        $this->assertStringContainsString('y так  esc ні', $question);
        $this->assertStringContainsString('Позначку не зняти: підтвердіть клавішею y', $afterEnter);

        $frame = str_replace("\u{202F}", ' ', implode("\n", array_map(fn (string $line) => Cells::strip($line), $app->frame())));
        $this->assertStringContainsString('Декларація за III кв. 2026 · подана 05.12.2026', $frame);
        $this->assertStringNotContainsString('D подано', $frame);
        $this->assertStringContainsString('API змінює подану декларацію лише на прийняту або відхилену', preg_replace('/\s+/u', ' ', Cells::strip($this->output->fetch())));
    }

    /**
     * Test that a role that may not write the quarter (a viewer as the acting user) is told so, naming the role, by
     * `P`, `p` and `D`, rather than nothing happening; nothing is written.
     *
     * @return void
     */
    public function testSaysTheRoleWhereItRefusesAQuartersKey(): void
    {
        $viewer = $this->userOf($this->profile->organization, 'viewer');
        $integration = $this->turnTerminalOn($this->owner, writes: true, actor: $viewer);
        Prompt::fake([]);
        $app = new TerminalApp(new SessionSource(new TerminalSession($viewer, $integration)), Prompt::terminal(), $this->output, $this->profile->id, 'auto', false, ['TERM' => 'xterm-256color']);
        $said = [];
        $this->feed($app, $this->toQuarter(), function (TerminalApp $app) use (&$said) {
            foreach (['P', Key::TAB, 'p', 'D'] as $key) {
                $app->handle($key);
                $said[$key] = $app->message;
            }

            return [];
        });

        $refusal = fn (string $what) => trans('terminal.role.refuses', ['role' => 'перегляд', 'what' => trans("terminal.role.what.$what")]);
        $this->assertSame($refusal('tax_pay'), $said['P']);
        $this->assertSame($refusal('tax_pay'), $said['p']);
        $this->assertSame($refusal('declaration'), $said['D']);
        $this->assertSame(0, TaxPayment::query()->withoutGlobalScopes()->count());
    }

    /**
     * Test that, where several accounts are listed and none is primary, `p` asks which on a form, and the payment is
     * from the one chosen; and that a primary account in a foreign currency is refused, nothing written.
     *
     * @return void
     */
    public function testChoosesTheAccountOrRefusesAForeignOne(): void
    {
        $other = $this->createAccount($this->profile, ['name' => 'Monobank ФОП', 'kind' => 'fop_bank', 'currency' => 'UAH']);
        $this->inProfile($this->profile, fn () => $this->profile->updateSettings(['taxes.payment_account_ids' => [$this->account->id, $other->id], 'taxes.default_account_id' => null]));

        $this->runApp([...$this->toQuarter(), 'p', Key::DOWN, Key::ENTER, Key::ENTER]);

        $this->assertMatchesRegularExpression('/┌ З якого рахунку сплачено\? ─+┐/u', Prompt::strippedContent());
        $this->assertSame($other->id, TaxPayment::query()->withoutGlobalScopes()->sole()->paid_from_account_id);

        $usd = $this->createAccount($this->profile, ['name' => 'Monobank ФОП USD', 'kind' => 'fop_bank', 'currency' => 'USD']);
        $this->inProfile($this->profile, fn () => $this->profile->updateSettings(['taxes.payment_account_ids' => [$usd->id], 'taxes.default_account_id' => $usd->id]));
        $before = $this->rows();
        $this->output->fetch();
        $this->runApp([...$this->toQuarter(), Key::TAB, 'p']);

        $this->assertSame($before, $this->rows());
        $this->assertStringContainsString('Рахунок Monobank ФОП USD у USD: сплату з нього', preg_replace('/\s+/u', ' ', Cells::strip($this->output->fetch())));
    }

    /**
     * Test that without changes allowed the tax writes are left out of the footer (Tab stays: it only moves), and
     * pressing them says where an owner allows changes, nothing written; and that in a range `P` and `D` say to open
     * one quarter.
     *
     * @return void
     */
    public function testWritesNothingWithoutChangesOrInARange(): void
    {
        $before = $this->rows();
        $app = $this->runApp([...$this->toQuarter(), Key::TAB, 'p', 'P', 'u', 'D'], writes: false);
        $output = Cells::strip($this->output->fetch());

        $this->assertSame($before, $this->rows());
        $this->assertSame(1, $app->taxLine);
        $this->assertStringContainsString('tab рядок', $output);
        $this->assertStringNotContainsString('p сплачено', $output);
        $this->assertStringNotContainsString('P усі сплачено', $output);
        $this->assertStringContainsString(trans('terminal.errors.read_only'), preg_replace('/\s+/u', ' ', $output));

        // A range of III and IV кв. 2026
        $this->runApp(['J', Key::ENTER, 'P', 'D']);
        $output = preg_replace('/\s+/u', ' ', Cells::strip($this->output->fetch()));
        $this->assertStringContainsString('D діє на один квартал: відкрийте один квартал, не діапазон.', $output);
        $this->assertSame($before, $this->rows());
    }

    /**
     * Get the keys which open III кв. 2026 from the overview (the current quarter, IV, is the first).
     *
     * @return list<string>
     */
    private function toQuarter(): array
    {
        return ['j', Key::ENTER];
    }

    /**
     * Run the app on the keys, then on what `$then` returns (given the app, after the keys), then `q`.
     *
     * @param list<string> $keys
     * @param (callable(TerminalApp): string)|null $then
     * @param bool $writes
     *
     * @return TerminalApp
     */
    private function runApp(array $keys, ?callable $then = null, bool $writes = true): TerminalApp
    {
        $app = $this->app($writes);
        $this->feed($app, $keys, $then === null ? null : fn (TerminalApp $app) => [$then($app)]);

        return $app;
    }

    /**
     * Run the app on the keys; once they are read, on the keys the callback returns (given the app as it is then);
     * then `q`.
     *
     * @param TerminalApp $app
     * @param list<string> $keys
     * @param (callable(TerminalApp): list<string>)|null $then
     *
     * @return void
     */
    private function feed(TerminalApp $app, array $keys, ?callable $then = null): void
    {
        $queue = $keys;
        $asked = $then === null;
        $left = 0;

        Prompt::terminal()->shouldReceive('read')->andReturnUsing(function () use (&$queue, &$asked, &$left, $then, $app) {
            if ($queue === [] && !$asked) {
                $asked = true;
                $queue = $then($app);
            }

            if ($queue !== []) {
                return array_shift($queue);
            }

            // Then out: a question left by Esc, the app by q
            $this->assertLessThan(20, ++$left, 'The app doesn\'t end.');

            return $app->question !== null ? Key::ESCAPE : 'q';
        });

        $app->run();
    }

    /**
     * Get the app on the ФОП, on the faked terminal at 100×40, through a session of the terminal's integration.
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
        Prompt::fake([]);

        return new TerminalApp(new SessionSource(new TerminalSession($this->owner, $integration->refresh())), Prompt::terminal(), $this->output, $this->profile->id, 'auto', false, ['TERM' => 'xterm-256color']);
    }

    /**
     * Get the footer's lines of the frame as it is now, joined by a space.
     *
     * @param TerminalApp $app
     *
     * @return string
     */
    private function footer(TerminalApp $app): string
    {
        $lines = array_map(fn (string $line) => trim(Cells::strip($line)), $app->frame());
        $first = array_key_last(array_filter($lines, fn (string $line) => str_starts_with($line, '? ') || str_starts_with($line, '! ') || str_starts_with($line, '● ')));

        return str_replace("\u{202F}", ' ', implode(' ', array_slice($lines, (int) $first)));
    }

    /**
     * Record a tax payment of the ФОП through the recorder, as the web app's API would.
     *
     * @param array<string, mixed> $data
     *
     * @return TaxPayment
     */
    private function record(array $data): TaxPayment
    {
        return $this->inProfile($this->profile, fn () => app(TaxPaymentRecorder::class)->record($this->profile, $data));
    }

    /**
     * Run the callback as the web app's requests, as the owner, and get the rows they leave; then roll them back.
     *
     * @param callable(): mixed $requests
     * @param string $table
     * @param int|null $id Only this row's.
     *
     * @return array<string, mixed>
     */
    private function asTheWebApp(callable $requests, string $table = 'tax_payments', ?int $id = null): array
    {
        DB::beginTransaction();

        try {
            $this->actingAs($this->owner);
            $requests();

            return $this->rows($table, $id);
        } finally {
            DB::rollBack();
            App::setLocale('uk');
        }
    }

    /**
     * Get the rows of the table, without their ids and the moments they were written at.
     *
     * @param string $table
     * @param int|null $id Only this row's.
     *
     * @return array<int, array<string, mixed>>
     */
    private function rows(string $table = 'tax_payments', ?int $id = null): array
    {
        return DB::table($table)->when($id !== null, fn ($query) => $query->where('id', $id))->orderBy('id')->get()->map(fn (object $row) => Arr::except((array) $row, ['id', 'created_at', 'updated_at']))->all();
    }

    /**
     * Assert that the model's audit entry of the event names the terminal as its user agent, and the owner as its
     * causer.
     *
     * @param TaxPayment $payment
     * @param string $event
     *
     * @return void
     */
    private function assertAuditedByTheTerminal(TaxPayment $payment, string $event): void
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
