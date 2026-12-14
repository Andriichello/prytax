<?php

namespace Tests\Feature\Console\Terminal;

use Core\Models\AuditLog;
use Core\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use Laravel\Prompts\Terminal;
use PryTax\Console\Terminal\AppTerminal;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\SessionEnded;
use PryTax\Console\Terminal\SessionSource;
use PryTax\Console\Terminal\TerminalApi;
use PryTax\Console\Terminal\TerminalApp;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Enums\InvoiceStatus;
use PryTax\Models\Account;
use PryTax\Models\Client;
use PryTax\Models\Contract;
use PryTax\Models\Integration;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use PryTax\Services\Invoices\InvoiceWriter;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class TerminalWritesTest.
 *
 * The full-screen app's writes (R4), driven by keys through the fake terminal on the app's own API and database: an
 * invoice's status keys ask on the footer (a date for «sent», refused in place when it isn't one) and land as the
 * web app's requests do (status, number, dates, the audit entry naming the terminal), the list and the invoice read
 * again; only the keys the status allows answer; without changes allowed the keys are left out and say where an owner
 * allows them; a refusal is one line on the footer with the tables as they were; a new invoice's form on the normal
 * screen makes the draft the web app's form makes, and the app comes back to the same place with the terminal's modes
 * right however the form ends (finished, Esc, Ctrl+C, a 422 asked again, a resize meanwhile).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class TerminalWritesTest extends TestCase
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
     * Set up the test: a ФОП with a USD account, on 5 December 2026, in Ukrainian.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
        $this->travelTo('2026-12-05 10:00:00');
        App::setLocale('uk');
        $this->profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $this->owner = $this->userOf($this->profile->organization);
        $this->account = $this->createAccount($this->profile);
        $this->output = new BufferedOutput(decorated: false);
    }

    /**
     * Test that `n` on the list asks the new invoice's form on the normal screen (the client chosen among two, its
     * only contract skipped, the month before today's filled in, the hours at the contract's rate), shows the summary, and makes
     * the draft the web app's form makes for one line: then the app is back on the list, the draft selected and said.
     *
     * @return void
     */
    public function testMakesANewInvoiceThroughTheForm(): void
    {
        [$client, $contract] = $this->createClientWithContract($this->profile);
        $this->createClientWithContract($this->profile, ['name' => 'Zephyr Works', 'abbreviation' => 'ZW']);
        $app = $this->runApp(['2', 'n', Key::DOWN, Key::UP, Key::ENTER, Key::ENTER, '8', '6', ',', '5', Key::ENTER, Key::ENTER, 'q']);
        $form = Prompt::strippedContent();

        $invoice = Invoice::query()->withoutGlobalScopes()->with('items')->sole();
        $this->assertSame(InvoiceStatus::Draft, $invoice->status);
        $this->assertSame([$client->id, $contract->id, $this->account->id], [$invoice->client_id, $invoice->contract_id, $invoice->receiving_account_id]);
        $this->assertSame(['2026-11-01', '2026-11-30', '2026-11-30', '2026-12-14'], [$invoice->period_start->toDateString(), $invoice->period_end->toDateString(), $invoice->issued_at->toDateString(), $invoice->due_at->toDateString()]);
        $this->assertSame(['USD', '3892.50', '3892.50'], [$invoice->currency, $invoice->subtotal, $invoice->total]);
        $this->assertSame([['hour', '86.50', '45.00', '3892.50', 'IT services in accordance with the Service Agreement dated April 13, 2023']], $invoice->items->map(fn ($item) => [$item->unit->value, $item->quantity, $item->unit_price, $item->amount, $item->description])->all());
        $this->assertAuditedByTheTerminal($invoice, 'created');

        $this->assertStringContainsString('Новий інвойс · ', $form);
        $this->assertMatchesRegularExpression('/┌ Клієнт ─+┐\n │ › ● Brightline Labs LLC +│\n │   ○ Zephyr Works +│/u', $form);
        $this->assertMatchesRegularExpression('/Разом\s+3.892\.50 USD/u', $form);
        $this->assertMatchesRegularExpression('/Сплатити до\s+14\.12\.2026/u', $form);
        $this->assertMatchesRegularExpression('/Рахунок\s+Wise USD/u', $form);
        $this->assertSame([TerminalApp::Invoices, $invoice->id], [$app->screen, $app->invoice]);
        $this->assertStringContainsString('Створено: чернетка, наступний номер ', Cells::strip($this->output->fetch()));
    }

    /**
     * Test that `z` on a draft asks on the footer, naming it, and Enter freezes it as the API's freeze does (its
     * number, its status), audited as the terminal's; the list and the invoice are read again.
     *
     * @return void
     */
    public function testFreezesADraftAfterTheQuestion(): void
    {
        $draft = $this->createDraft();
        $app = $this->runApp(['2', Key::ENTER, 'z', Key::ENTER, 'q']);
        $output = Cells::strip($this->output->fetch());
        $draft->refresh();

        $this->assertSame(InvoiceStatus::Ready, $draft->status);
        $this->assertNotNull($draft->number);
        $this->assertStringContainsString('? Заморозити чернетку, наступний номер ' . $draft->number . '?  enter так  esc ні', $output);
        $this->assertStringContainsString('Заморожено: ' . $draft->number . '.', $output);
        $this->assertAuditedByTheTerminal($draft, 'updated');
        $this->assertSame('ready', $app->invoiceDetails[$draft->id]['status']);
    }

    /**
     * Test that `s` on a ready invoice asks a date with today filled in, refuses one that isn't a date in place
     * (keeping what was typed), and marks it as sent on the date typed.
     *
     * @return void
     */
    public function testMarksAnInvoiceAsSentOnTheDateTyped(): void
    {
        $invoice = $this->createFrozenInvoice($this->profile, $this->account);
        $keys = ['2', Key::ENTER, 's', ...array_fill(0, 10, Key::BACKSPACE), ...str_split('32.13.2026'), Key::ENTER, Key::CTRL_U, ...str_split('01.12.2026'), Key::ENTER, 'q'];
        $this->runApp($keys);
        $output = Cells::strip($this->output->fetch());

        $this->assertStringContainsString('? Надіслано інвойс ' . $invoice->number . ': 05.12.2026', $output);
        $this->assertStringContainsString('! Дата — як ДД.ММ.РРРР: 32.13.2026', $output);
        $this->assertSame([InvoiceStatus::Sent, '2026-12-01'], [$invoice->refresh()->status, $invoice->sent_at->toDateString()]);
        $this->assertStringContainsString('Надіслано: ' . $invoice->number . ', 01.12.2026.', $output);
    }

    /**
     * Test that a no, Esc or Ctrl+C leaves the question and writes nothing; and Backspace on a draft deletes it after a
     * yes, back on the list.
     *
     * @return void
     */
    public function testLeavesTheQuestionOrDeletesTheDraft(): void
    {
        $draft = $this->createDraft();
        $app = $this->runApp(['2', Key::ENTER, Key::BACKSPACE, 'n', Key::DELETE, Key::ESCAPE, 'z', Key::CTRL_C, 'q']);

        $this->assertSame(InvoiceStatus::Draft, $draft->refresh()->status);
        $this->assertSame(TerminalApp::Invoice, $app->screen);
        $this->assertFalse($app->quitting && $app->exitCode !== 0);

        $app = $this->runApp(['2', Key::ENTER, Key::BACKSPACE, 'y', 'q']);

        // Deleted as the API's DELETE deletes a draft: softly
        $this->assertSoftDeleted('invoices', ['id' => $draft->id]);
        $this->assertSame(TerminalApp::Invoices, $app->screen);
        $this->assertStringContainsString('Видалено: чернетка, наступний номер ', Cells::strip($this->output->fetch()));
    }

    /**
     * Test that the keys an invoice's status doesn't allow neither show nor answer: cancel neither, while money of its
     * receipts is kept, which the API always refuses (`InvoiceLifecycle::cancel`); and that a refusal of the API (a
     * cancel of an invoice whose receipt came after it was read) is one line on the footer, the tables as they were.
     *
     * @return void
     */
    public function testAnswersOnlyTheStatussKeysAndSaysARefusal(): void
    {
        $invoice = $this->createFrozenInvoice($this->profile, $this->account);
        $this->cacheRates(['USD' => ['2026-10-05' => '41.3478', '2026-12-05' => '42.1234']]);
        $this->recordReceipt($this->profile, $invoice, $this->account, ['amount' => '100.00']);
        $before = $this->tables();
        $app = $this->runApp(['2', Key::ENTER, 'q']);
        $output = Cells::strip($this->output->fetch());

        $this->assertStringContainsString('s надіслано  p надходження', $output);
        $this->assertStringNotContainsString('скасувати', $output);
        $this->assertStringNotContainsString('заморозити', $output);
        $this->assertStringNotContainsString('у чернетки', $output);
        $this->assertStringNotContainsString('Видалити', $output);
        $this->assertStringNotContainsString('Скасувати', $output);
        $this->assertNull($app->question);
        $this->assertSame($before, $this->tables());
        $this->assertSame(InvoiceStatus::Ready, $invoice->refresh()->status);
        $this->assertSame(TerminalApp::Invoice, $app->screen);

        // Read without receipts, then one recorded meanwhile: the API's refusal is one line on the footer
        $other = $this->createFrozenInvoice($this->profile, $this->account, ['period_start' => '2026-11-01', 'period_end' => '2026-11-30']);
        $footer = $this->footerAfter(['2', Key::ENTER, function () use ($other) {
            $this->recordReceipt($this->profile, $other, $this->account, ['amount' => '100.00', 'received_at' => '2026-12-05']);

            return 'x';
        }, Key::ENTER]);

        $this->assertMatchesRegularExpression('/^! Не зроблено: .*100\.00 USD/u', $footer);
        $this->assertSame(InvoiceStatus::Ready, $other->refresh()->status);
    }

    /**
     * Test that each of an invoice's write keys pressed where its status doesn't allow it says in one line why not, as
     * the API's rules are (`x` on an invoice with receipts: delete them, or cancel it in the web app), nothing written;
     * a key of no meaning on the screen stays silent.
     *
     * @return void
     */
    public function testSaysWhyAKeyTheStatusDoesntAllowDoesNothing(): void
    {
        $invoice = $this->createFrozenInvoice($this->profile, $this->account);
        $this->cacheRates(['USD' => ['2026-10-05' => '41.3478', '2026-12-05' => '42.1234']]);
        $this->recordReceipt($this->profile, $invoice, $this->account, ['amount' => '100.00']);
        $before = $this->tables();
        $after = fn (string $key) => $this->footerAfter(['2', Key::ENTER, $key]);

        $this->assertSame('! Інвойс із надходженнями не скасувати: видаліть їх або скасуйте його у вебзастосунку, перенісши надходження на інвойс, що його замінює.', $after('x'));
        $this->assertSame('! Заморозити можна лише чернетку, а цей інвойс — «готовий».', $after('z'));
        $this->assertSame('! Не повернути в чернетки: за інвойсом є надходження.', $after('Z'));
        $this->assertSame('! Видалити можна лише чернетку, а цей інвойс — «готовий».', $after(Key::BACKSPACE));
        $this->assertDoesNotMatchRegularExpression('/^! /', $after('w'));
        $this->assertSame($before, $this->tables());

        // Sent with receipts: `Z` names the receipts, not the status
        $invoice->forceFill(['status' => InvoiceStatus::Sent, 'sent_at' => '2026-12-01'])->save();
        $this->assertSame('! Не повернути в чернетки: за інвойсом є надходження.', $after('Z'));
        $this->assertSame(InvoiceStatus::Sent, $invoice->refresh()->status);

        $draft = $this->createDraft();
        // The draft, of a later period, is the list's first
        $draftFooter = $after;
        $this->assertSame('! Позначити надісланим можна лише готовий (заморожений) інвойс, а цей — «чернетка».', $draftFooter('s'));
        $this->assertSame('! Надходження записують до замороженого інвойсу із залишком, а цей — «чернетка».', $draftFooter('p'));
        $this->assertSame('! Скасувати можна лише готовий або надісланий інвойс, а цей — «чернетка».', $draftFooter('x'));
        $this->assertSame(InvoiceStatus::Draft, $draft->refresh()->status);
    }

    /**
     * Test that without changes allowed the write keys are left out of the footer, pressing one says where an owner
     * allows them, and nothing is written; changes taken back after the app read them refuse the write itself.
     *
     * @return void
     */
    public function testWritesNothingWithoutChangesAllowed(): void
    {
        $draft = $this->createDraft();
        $before = $this->tables();
        $footer = $this->footerAfter(['2', Key::ENTER, 'z'], writes: false);

        $this->assertStringNotContainsString('заморозити', Cells::strip($this->output->fetch()));
        $this->assertSame('! ' . trans('terminal.errors.read_only'), $footer);
        $footer = $this->footerAfter(['2', 'n'], writes: false);
        $this->assertStringNotContainsString('n новий', Cells::strip($this->output->fetch()));
        $this->assertSame('! ' . trans('terminal.errors.read_only'), $footer);
        $this->assertSame($before, $this->tables());

        // Allowed when the app read the integration, taken back before the yes: the write is refused on the footer
        $footer = $this->footerAfter(['2', Key::ENTER, 'z', function () {
            Integration::of($this->profile->organization_id, Integration::TERMINAL)->forceFill(['writes_enabled_at' => null])->save();

            return Key::ENTER;
        }]);

        $this->assertSame('! ' . trans('terminal.app.refused', ['message' => trans('terminal.errors.read_only')]), $footer);
        $this->assertSame(InvoiceStatus::Draft, $draft->refresh()->status);
    }

    /**
     * Test that the integration turned off before the yes ends the app: the terminal restored, the session's end
     * passed on for the command to say.
     *
     * @return void
     */
    public function testLeavesWhenTheIntegrationIsTurnedOffBeforeTheWrite(): void
    {
        $draft = $this->createDraft();
        Prompt::fake(['2', Key::ENTER, 'z']);
        $app = $this->app();
        Prompt::terminal()->shouldReceive('read')->once()->andReturnUsing(function () {
            Integration::of($this->profile->organization_id, Integration::TERMINAL)->forceFill(['enabled_at' => null, 'disabled_at' => now()])->save();

            return Key::ENTER;
        });

        try {
            $app->run();
            $this->fail('The app went on after the terminal was turned off.');
        } catch (SessionEnded $ended) {
            $this->assertSame(trans('terminal.errors.off'), $ended->getMessage());
        }

        $this->assertStringEndsWith("\e[?25h\e[?1049l", $this->output->fetch());
        $this->assertSame(InvoiceStatus::Draft, $draft->refresh()->status);
    }

    /**
     * Test that a form left by Esc, or by Ctrl+C (which Prompts would end the process with), writes nothing and comes
     * back to the same place: the full screen taken back, the app's tty mode set again, the cursor hidden, the line
     * wrap off; and the app quits normally after.
     *
     * @return void
     */
    public function testComesBackFromACancelledForm(): void
    {
        $this->createClientWithContract($this->profile);
        $before = $this->tables();

        foreach ([Key::ESCAPE, Key::CTRL_C] as $key) {
            Prompt::fake(['2', Key::DOWN, 'n', $key, 'q']);
            Prompt::terminal()->shouldReceive('setTty')->with('-icanon -isig -echo -ixon')->twice();
            $app = $this->app();

            $this->assertSame(0, $app->run());

            $output = $this->output->fetch();
            $this->assertSame($before, $this->tables());
            $this->assertSame([TerminalApp::Invoices, 'invoices'], [$app->screen, $app->tab]);
            $this->assertStringContainsString("\e[0m\e[?2026l\e[?7h\e[?25h\e[?1049l\e[?1049h\e[?25l\e[?7l\e[2J", $output);
            $this->assertStringEndsWith("\e[0m\e[?2026l\e[?7h\e[?25h\e[?1049l", $output);
            $this->assertStringContainsString('Скасовано.', Prompt::strippedContent());
        }
    }

    /**
     * Test that a form is watched as a screen is (`AppTerminal`): a terminal that answered the device attributes and
     * stops answering while the new invoice's form is open (a `docker exec` whose client was killed) cancels the form,
     * writes nothing and ends the app with 129, as on a screen, within the watch's time.
     *
     * @return void
     */
    public function testEndsTheAppWhenItsTerminalStopsAnsweringInAForm(): void
    {
        $this->createClientWithContract($this->profile);
        $this->createClientWithContract($this->profile, ['name' => 'Zephyr Works', 'abbreviation' => 'ZW']);
        $before = $this->tables();
        Prompt::fake([]);
        $terminal = $this->watchedTerminal(['2', 'n', Key::ENTER, Key::ENTER, '8'], answering: false);
        $start = microtime(true);

        $this->assertSame(129, $this->app(terminal: $terminal)->run());

        $this->assertSame($before, $this->tables());
        $this->assertTrue($terminal->gone);
        $this->assertLessThan(4.0, microtime(true) - $start);
        $this->assertStringContainsString('Години', Prompt::strippedContent());
    }

    /**
     * Test that a live terminal's form is never ended by the watch however long it stays open, and that its answers to
     * the asks, which arrive on the same input as the typing (alone, glued to a typed key, split across two reads),
     * never reach a field nor cancel the form: the draft is made with exactly what was typed.
     *
     * @return void
     */
    public function testALiveTerminalsAnswersNeverReachAForm(): void
    {
        $this->createClientWithContract($this->profile);
        $this->createClientWithContract($this->profile, ['name' => 'Zephyr Works', 'abbreviation' => 'ZW']);
        Prompt::fake([]);
        $steps = ['2', 'n', 0.4, Key::ENTER, Key::ENTER, 0.4, "\e[?62;22c8", "6\e[?62;", '22c', "\e[?62;22c", 0.4, Key::ENTER, Key::ENTER, 'q'];
        $terminal = $this->watchedTerminal($steps, answering: true);

        $this->assertSame(0, $this->app(terminal: $terminal)->run());

        $invoice = Invoice::query()->withoutGlobalScopes()->with('items')->sole();
        $this->assertSame(['86.00'], $invoice->items->pluck('quantity')->all());
        $this->assertGreaterThan(3, $terminal->asks);
        $this->assertFalse($terminal->gone);
    }

    /**
     * Test that a key the invoice's status allows but the role doesn't (a viewer as the acting user) says so, naming
     * the role, as `n`, `p` and `+` do, rather than doing nothing; nothing is written.
     *
     * @return void
     */
    public function testSaysTheRoleWhereItRefusesAnInvoicesKey(): void
    {
        $this->createDraft();
        $ready = $this->createFrozenInvoice($this->profile, $this->account, ['period_start' => '2026-10-01', 'period_end' => '2026-10-31']);
        $viewer = $this->userOf($this->profile->organization, 'viewer');
        $integration = $this->turnTerminalOn($this->owner, writes: true, actor: $viewer);
        $before = $this->tables();
        $refusal = fn (string $what) => '! ' . trans('terminal.role.refuses', ['role' => 'перегляд', 'what' => trans("terminal.role.what.$what")]);
        $footer = function (array $keys) use ($viewer, $integration): string {
            Prompt::fake([]);
            $app = new TerminalApp(new SessionSource(new TerminalSession($viewer, $integration)), Prompt::terminal(), $this->output, $this->profile->id, 'auto', false, ['TERM' => 'xterm-256color']);
            $footer = '';

            foreach ($keys as $key) {
                Prompt::terminal()->shouldReceive('read')->once()->andReturn($key);
            }

            Prompt::terminal()->shouldReceive('read')->once()->andReturnUsing(function () use ($app, &$footer) {
                $footer = $this->footerOf($app);

                return 'q';
            });
            $app->run();

            return $footer;
        };

        // The draft is first in the list: z and Backspace; then the ready one: s, x, p
        $this->assertSame($refusal('change_invoice'), $footer(['2', Key::ENTER, 'z']));
        $this->assertSame($refusal('change_invoice'), $footer(['2', Key::ENTER, Key::BACKSPACE]));
        $this->assertSame($refusal('change_invoice'), $footer(['2', Key::DOWN, Key::ENTER, 's']));
        $this->assertSame($refusal('change_invoice'), $footer(['2', Key::DOWN, Key::ENTER, 'x']));
        $this->assertSame($refusal('receipt'), $footer(['2', Key::DOWN, Key::ENTER, 'p']));
        $this->assertSame($refusal('create_invoice'), $footer(['2', 'n']));
        $this->assertSame($before, $this->tables());
        $this->assertSame(InvoiceStatus::Ready, $ready->refresh()->status);
    }

    /**
     * Test that a 422 of the API puts its message under the field it belongs to and asks the form again with what was
     * typed; the draft is made with what is typed then.
     *
     * @return void
     */
    public function testAsksTheFormAgainAfterTheApiRefusesIt(): void
    {
        $this->createClientWithContract($this->profile);
        $this->runApp(['2', 'n', Key::ENTER, ...str_split('99999999.99'), Key::ENTER, Key::ENTER, Key::ENTER, ...array_fill(0, 11, Key::BACKSPACE), '1', '0', Key::ENTER, Key::ENTER, 'q']);
        $form = Prompt::strippedContent();

        // Asked again with what was typed, the API's message (its max) under the hours' field
        $this->assertMatchesRegularExpression('/┌ Години \(ставка 45\.00 USD\) ─+┐\n │ 99999999\.99 +│\n └─+┘\n  ⚠ [^\n]*99999999/u', $form);
        $this->assertSame('450.00', Invoice::query()->withoutGlobalScopes()->sole()->total);
    }

    /**
     * Test that a long list of clients is searched by what is typed, and that a client with work types and no earlier
     * invoice to repeat is refused with "make the first one in the web app" as soon as it is chosen (the month not
     * asked), on the footer, nothing written.
     *
     * @return void
     */
    public function testSearchesTheClientsAndRefusesWhatOnlyTheWebAppMakes(): void
    {
        foreach (range(1, 8) as $index) {
            $this->createClientWithContract($this->profile, ['name' => "Client $index", 'abbreviation' => "C$index"]);
        }

        [$nordwave] = $this->createClientWithContract($this->profile, ['name' => 'Nordwave GmbH', 'abbreviation' => 'NW']);
        $this->inProfile($this->profile, fn () => $nordwave->chargeTypes()->create(['name' => 'Billable', 'profile_id' => $this->profile->id]));
        $before = $this->tables();
        $footer = $this->footerAfter(['2', 'n', 'n', 'o', 'r', 'd', Key::DOWN, Key::ENTER]);

        $this->assertStringContainsString('почніть вводити назву', Prompt::strippedContent());
        // Refused as soon as it is chosen: the month isn't asked
        $this->assertStringNotContainsString('Місяць', Prompt::strippedContent());
        $this->assertSame('! ' . trans('terminal.app.refused', ['message' => trans('terminal.new_invoice.web_only', ['reason' => trans('terminal.new_invoice.reasons.first_in_web')])]), $footer);
        $this->assertSame($before, $this->tables());
    }

    /**
     * Test that at 60 columns the form, its summary and its messages are cut nowhere, and a resize meanwhile is drawn
     * at when the app comes back.
     *
     * @return void
     */
    public function testFitsTheFormIn60ColumnsAndTakesTheNewSizeBack(): void
    {
        $this->createClientWithContract($this->profile, ['name' => 'Brightline Labs Limited Liability Company of Delaware']);
        $cols = 60;
        $keys = ['2', 'n', Key::ENTER, '8', Key::ENTER, Key::ENTER, 'q'];
        Prompt::fake([]);
        Prompt::terminal()->shouldReceive('cols')->andReturnUsing(function () use (&$cols) {
            return $cols;
        });
        Prompt::terminal()->shouldReceive('lines')->andReturn(15);
        Prompt::terminal()->shouldReceive('read')->andReturnUsing(function () use (&$keys, &$cols) {
            $key = array_shift($keys);
            // The window is made wider while the summary's question is asked
            $cols = $key === 'q' ? 100 : $cols;

            return $key;
        });
        $app = $this->app();
        $app->run();

        foreach (explode("\n", Prompt::strippedContent()) as $line) {
            $this->assertLessThanOrEqual(60, mb_strwidth($line), $line);
            $this->assertStringNotContainsString('…', $line);
        }

        $this->assertStringContainsString('Delaware', Prompt::strippedContent());
        $this->assertSame([100, 15], $app->size);
    }

    /**
     * Test that `n` for a client with work types repeats the lines of its last invoice (a cancelled one, a draft, a
     * deleted one and a virtual record of later periods passed over): the form says which invoice it repeats and its
     * lines, asks only each line's hours at the contract's rate for the new period for its work type (Billable's
     * changed from 45.00 to 50.00 on 01.11.2026), and the draft keeps the lines' order; its rows equal those the API
     * stores for the web app's form's body of those lines, and the summary's total is the stored one.
     *
     * @return void
     */
    public function testRepeatsTheLinesOfTheLastInvoiceAtTheNewPeriodsRates(): void
    {
        [$client, $contract, $template, $ids] = $this->createClientWithWorkTypes($this->profile, $this->account);
        $later = fn (string $start, string $end, bool $freeze = true) => $this->createInvoiceOf($this->profile, $this->account, $contract, ['period_start' => $start, 'period_end' => $end, 'items' => [['charge_type_id' => $ids['Billable'], 'quantity' => '1']]], $freeze);
        $later('2026-11-01', '2026-11-30')->forceFill(['status' => InvoiceStatus::Cancelled, 'cancelled_at' => now()])->save();
        $later('2026-12-01', '2026-12-31', false);
        Invoice::query()->withoutGlobalScopes()->whereKey($later('2026-11-01', '2026-11-15')->id)->update(['deleted_at' => now()]);
        // A virtual record has no document; given a line here, it is still never repeated
        DB::table('invoices')->where('id', $later('2026-11-16', '2026-11-30', false)->id)->update(['source' => 'virtual', 'status' => 'paid', 'due_at' => null]);
        $before = Invoice::query()->withoutGlobalScopes()->withTrashed()->max('id');

        $web = $this->asTheWebApp(function () use ($client, $contract, $ids) {
            $defaults = $this->getJson($this->profilePath($this->profile, 'invoices/defaults') . '?' . http_build_query(['client_id' => $client->id, 'contract_id' => $contract->id, 'period_end' => '2026-11-30']))->assertOk()->json('data');
            $this->postJson($this->profilePath($this->profile, 'invoices'), $this->webBody($client, $contract, $defaults, [
                ['project_id' => $ids['PROTO'], 'charge_type_id' => $ids['Billable'], 'description' => $defaults['description'], 'unit' => 'hour', 'quantity' => '80.00', 'unit_price' => '50.00'],
                ['project_id' => $ids['CORE'], 'charge_type_id' => $ids['Overhead'], 'description' => $defaults['description'], 'unit' => 'hour', 'quantity' => '6.50', 'unit_price' => '35.00'],
            ]))->assertCreated();
        }, $before);

        $this->runApp(['2', 'n', Key::ENTER, '8', '0', Key::ENTER, '6', ',', '5', Key::ENTER, Key::ENTER, 'q']);
        $form = Prompt::strippedContent();
        $invoice = Invoice::query()->withoutGlobalScopes()->where('id', '>', $before)->with('items')->sole();

        $this->assertSame($web, $this->createdRows($before));
        $this->assertSame([['PROTO', 'Billable', '80.00', '50.00', '4000.00'], ['CORE', 'Overhead', '6.50', '35.00', '227.50']], $invoice->items->map(fn ($item) => [$item->project_code, $item->charge_type, $item->quantity, $item->unit_price, $item->amount])->all());
        $this->assertSame(['4227.50', '2026-11-01', '2026-11-30'], [$invoice->total, $invoice->period_start->toDateString(), $invoice->period_end->toDateString()]);
        $this->assertAuditedByTheTerminal($invoice, 'created');

        $this->assertStringContainsString("Як останній: $template->number · 10.2026", $form);
        $this->assertStringContainsString("1. PROTO · Billable · год\n    IT services in accordance with the Service Agreement", $form);
        $this->assertStringContainsString('2. CORE · Overhead · год', $form);
        $this->assertStringContainsString('┌ 1. Години (ставка 50.00 USD) ', $form);
        $this->assertStringContainsString('┌ 2. Години (ставка 35.00 USD) ', $form);
        $this->assertMatchesRegularExpression("/Повторює +$template->number · 10\\.2026\n Позиція 1 +PROTO · Billable\n +IT services/u", $form);
        $this->assertMatchesRegularExpression('/80 год × 50\.00 = 4.000\.00 USD\n Позиція 2 +CORE · Overhead/u', $form);
        $this->assertMatchesRegularExpression('/Разом +4.227\.50 USD/u', $form);
        $this->assertStringNotContainsString('┌ Як ', $form);
    }

    /**
     * Test that a line's `0` leaves it out (the API is sent the others only) while an empty field is refused in place
     * (a stray Enter never drops a line), a `0` leaving every line out is refused in place too, saying one must stay
     * (its box drawn once, the lines before it not asked again), and a 422 of a line goes under that line's field, the
     * form asked again with what was typed.
     *
     * @return void
     */
    public function testLeavesALineOutAndPutsALinesRefusalUnderIt(): void
    {
        $this->createClientWithWorkTypes($this->profile, $this->account);
        $this->runApp([
            '2', 'n', Key::ENTER,
            // An empty field refused in place; the first left out by `0`; the second's `0` refused in place
            Key::ENTER, '0', Key::ENTER, '0', Key::ENTER,
            Key::BACKSPACE, ...str_split('99999999.99'), Key::ENTER, Key::ENTER,
            // The API refuses the second line's hours: asked again under it
            Key::ENTER, Key::ENTER, ...array_fill(0, 11, Key::BACKSPACE), '1', '0', Key::ENTER, Key::ENTER,
            'q',
        ]);
        $form = Prompt::strippedContent();
        $invoice = Invoice::query()->withoutGlobalScopes()->where('period_start', '2026-11-01')->with('items')->sole();

        $this->assertMatchesRegularExpression('/┌ 1\. Години \(ставка 50\.00 USD\) ─+┐\n │ 0 — без цієї позиції +│\n └─+┘\n  ⚠ Вкажіть години, або 0, щоб пропустити позицію/u', $form);
        $this->assertMatchesRegularExpression('/┌ 2\. Години \(ставка 35\.00 USD\) ─+┐\n │ 0 +│\n └─+┘\n  ⚠ Залиште хоч одну позицію/u', $form);
        $this->assertSame(1, substr_count($form, 'Залиште хоч одну позицію'));
        $this->assertDoesNotMatchRegularExpression('/┌ 1\. Години[^\n]*\n │ 0 +│\n └─+┘\n  ⚠ Залиште/u', $form);
        $this->assertMatchesRegularExpression('/┌ 2\. Години \(ставка 35\.00 USD\) ─+┐\n │ 99999999\.99 +│\n └─+┘\n  ⚠ [^\n]*99999999/u', $form);
        $this->assertStringContainsString('без неї', $form);
        $this->assertSame([['CORE', 'Overhead', 'hour', '10.00', '35.00']], $invoice->items->map(fn ($item) => [$item->project_code, $item->charge_type, $item->unit->value, $item->quantity, $item->unit_price])->all());
        $this->assertSame('350.00', $invoice->total);
    }

    /**
     * Test that a client without work types whose last invoice has fixed lines is asked the way (as the last one
     * first), each line's amount filled with the last one; a description naming the last invoice's month names the new
     * one (`October 2026` → `November 2026`, `жовтень 2026` → `листопад 2026`), which the summary notes; and «change
     * the descriptions» asks each kept line's, filled with the present one, then shows the summary again.
     *
     * @return void
     */
    public function testRepeatsFixedLinesAndChangesTheirDescriptions(): void
    {
        [, $contract] = $this->createClientWithContract($this->profile, ['name' => 'Nordwave GmbH', 'abbreviation' => 'NW']);
        $this->createInvoiceOf($this->profile, $this->account, $contract, ['items' => [
            ['unit' => 'fixed', 'quantity' => '1', 'unit_price' => '1200.00', 'description' => 'Development — October 2026'],
            ['unit' => 'fixed', 'quantity' => '1', 'unit_price' => '300.00', 'description' => 'Підтримка, жовтень 2026'],
        ]]);
        $this->runApp([
            '2', 'n', Key::ENTER, Key::ENTER,
            Key::ENTER, ...array_fill(0, 6, Key::BACKSPACE), '3', '5', '0', Key::ENTER,
            Key::DOWN, Key::ENTER, ...str_split(' (milestone 2)'), Key::ENTER, Key::ENTER,
            Key::ENTER, 'q',
        ]);
        $form = Prompt::strippedContent();
        $invoice = Invoice::query()->withoutGlobalScopes()->where('period_start', '2026-11-01')->with('items')->sole();

        $this->assertMatchesRegularExpression('/┌ Як ─+┐\n │ › ● Як останній, NW-2026-10-31-1 +│\n │   ○ Одна позиція: години або сума +│/u', $form);
        $this->assertMatchesRegularExpression('/┌ 1\. Сума, USD ─+┐\n │ 1200\.00 +│/u', $form);
        $this->assertMatchesRegularExpression('/Позиція 1 +Development — November 2026\n +1.200\.00 USD/u', $form);
        $this->assertMatchesRegularExpression('/Позиція 2 +Підтримка, листопад 2026\n +350\.00 USD/u', $form);
        $this->assertMatchesRegularExpression('/позиція 1 названа новим місяцем: «October 2026»\s+тепер\s+«November\s+2026»/u', $form);
        $this->assertMatchesRegularExpression('/позиція 2 названа новим місяцем: «жовтень 2026» тепер\s+«листопад\s+2026»/u', $form);
        $this->assertStringContainsString("1. сума\n    Development — November 2026", $form);
        $this->assertMatchesRegularExpression('/┌ 2\. Опис ─+┐\n │ Підтримка, листопад 2026 +│/u', $form);
        $this->assertMatchesRegularExpression('/Позиція 1 +Development — November 2026 \(milestone 2\)/u', $form);
        $this->assertSame([
            ['fixed', null, null, '1.00', '1200.00', 'Development — November 2026 (milestone 2)'],
            ['fixed', null, null, '1.00', '350.00', 'Підтримка, листопад 2026'],
        ], $invoice->items->map(fn ($item) => [$item->unit->value, $item->project_id, $item->charge_type_id, $item->quantity, $item->unit_price, $item->description])->all());
        $this->assertSame('1550.00', $invoice->total);
    }

    /**
     * Test that the lines' form left at any step (Esc at a line, Ctrl+C at a description, «Скасувати» at the
     * summary's question) writes nothing and comes back to the list.
     *
     * @return void
     */
    public function testWritesNothingWhenTheLinesFormIsLeftAtAnyStep(): void
    {
        $this->createClientWithWorkTypes($this->profile, $this->account);
        $before = $this->tables();

        foreach ([
            [Key::ENTER, Key::ESCAPE],
            [Key::ENTER, '8', Key::ENTER, Key::CTRL_C],
            [Key::ENTER, '8', Key::ENTER, '0', Key::ENTER, Key::DOWN, Key::ENTER, Key::CTRL_C],
            [Key::ENTER, '8', Key::ENTER, '0', Key::ENTER, Key::DOWN, Key::DOWN, Key::ENTER],
        ] as $step => $keys) {
            $app = $this->runApp(['2', 'n', ...$keys, 'q']);

            $this->assertSame($before, $this->tables());
            $this->assertSame(TerminalApp::Invoices, $app->screen);
            $this->assertStringContainsString($step === 3 ? '│ Скасувати ' : 'Скасовано.', Prompt::strippedContent());
        }
    }

    /**
     * Create a draft of the ФОП: 10 hours at 45.00 for November 2026.
     *
     * @return Invoice
     */
    private function createDraft(): Invoice
    {
        [$client, $contract] = $this->createClientWithContract($this->profile);

        return $this->inProfile($this->profile, fn () => app(InvoiceWriter::class)->create($this->profile, [
            'client_id' => $client->id,
            'contract_id' => $contract->id,
            'receiving_account_id' => $this->account->id,
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'items' => [['quantity' => '10']],
        ]));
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
     * Get the app on the ФОП, on the faked terminal (or the one given), through a session of the terminal's
     * integration.
     *
     * @param bool $writes
     * @param Terminal|null $terminal
     *
     * @return TerminalApp
     */
    private function app(bool $writes = true, ?Terminal $terminal = null): TerminalApp
    {
        $integration = Integration::query()->withoutGlobalScopes()->where('organization_id', $this->profile->organization_id)->where('kind', Integration::TERMINAL)->first()
            ?? $this->turnTerminalOn($this->owner, $writes);
        $integration->forceFill(['writes_enabled_at' => $writes ? now() : null, 'writes_enabled_by_user_id' => $writes ? $this->owner->id : null])->save();

        return new TerminalApp(new SessionSource(new TerminalSession($this->owner, $integration->refresh())), $terminal ?? Prompt::terminal(), $this->output, $this->profile->id, 'auto', false, ['TERM' => 'xterm-256color']);
    }

    /**
     * Get an app terminal on a pair of sockets, watching its terminal with short waits (asked after 0.1 s of silence,
     * every 0.1 s after, for the last time after 0.3 s, gone 0.1 s later), that has answered the device attributes:
     * each read first sends the next step's keys (a number: that many seconds of silence), and, while answering, the
     * fake terminal answers each ask. After 8 s it counts as gone, so a test that would wait for ever ends.
     *
     * @param list<string|float> $steps
     * @param bool $answering
     *
     * @return AppTerminal&object{asks: int}
     */
    private function watchedTerminal(array $steps, bool $answering): AppTerminal
    {
        $input = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $output = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        stream_set_blocking($output[1], false);
        fwrite($input[1], "\e[?62;22c");

        $terminal = new class($steps, $answering, $input, $output) extends AppTerminal
        {
            /**
             * How often the terminal was asked for its device attributes.
             *
             * @var int
             */
            public int $asks = 0;

            /**
             * Until when the current silence lasts.
             *
             * @var float
             */
            protected float $silentUntil = 0.0;

            /**
             * When it was made.
             *
             * @var float
             */
            protected float $started;

            /**
             * @param list<string|float> $steps
             * @param bool $answering
             * @param array{0: resource, 1: resource} $sockets
             * @param array{0: resource, 1: resource} $queries
             */
            public function __construct(public array $steps, public bool $answering, public array $sockets, public array $queries)
            {
                parent::__construct(0.05, $sockets[0], $queries[0], 0.1, 0.3, 0.1);
                $this->started = microtime(true);
            }

            public function read(): string
            {
                // A test that would hang ends instead, late: its own check of the time fails
                $this->gone = $this->gone || microtime(true) - $this->started > 8.0;
                $asks = substr_count((string) fread($this->queries[1], 1024), "\e[c");
                $this->asks += $asks;

                if ($asks > 0 && $this->answering) {
                    fwrite($this->sockets[1], "\e[?62;22c");
                }

                if (microtime(true) >= $this->silentUntil && $this->steps !== []) {
                    $step = array_shift($this->steps);

                    if (is_float($step)) {
                        $this->silentUntil = microtime(true) + $step;
                    } else {
                        fwrite($this->sockets[1], $step);
                        usleep(20_000);
                    }
                }

                return parent::read();
            }

            public function setTty(string $mode): void
            {
                //
            }

            public function restoreTty(): void
            {
                //
            }

            public function initDimensions(): void
            {
                $this->size = [80, 24];
            }
        };
        $terminal->probe();

        return $terminal;
    }

    /**
     * Run the app on the keys (a closure is called for its key when it is read), and get the footer's message as it is
     * drawn after the last of them; then `q` quits.
     *
     * @param list<string|callable(): string> $keys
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
            Prompt::terminal()->shouldReceive('read')->once()->andReturnUsing(is_string($key) ? fn () => $key : $key);
        }

        Prompt::terminal()->shouldReceive('read')->once()->andReturnUsing(function () use ($app, &$footer) {
            $footer = $this->footerOf($app);

            return 'q';
        });
        $app->run();

        return $footer;
    }

    /**
     * Get the footer's message of the app's frame, its lines joined.
     *
     * @param TerminalApp $app
     *
     * @return string
     */
    private function footerOf(TerminalApp $app): string
    {
        $lines = array_map(fn (string $line) => trim(Cells::strip($line)), $app->frame());
        $first = array_key_last(array_filter($lines, fn (string $line) => str_starts_with($line, '! ') || str_starts_with($line, '● ')));

        return implode(' ', array_slice($lines, (int) $first));
    }

    /**
     * Get the body the web app's form sends for a new invoice of November 2026 with the items (its `payload()`), from
     * the defaults it asked for.
     *
     * @param Client $client
     * @param Contract $contract
     * @param array<string, mixed> $defaults
     * @param list<array<string, mixed>> $items
     *
     * @return array<string, mixed>
     */
    private function webBody(Client $client, Contract $contract, array $defaults, array $items): array
    {
        $sections = $defaults['payment_sections'];

        return [
            'source' => 'generated',
            'client_id' => $client->id,
            'contract_id' => $contract->id,
            'receiving_account_id' => $defaults['receiving_account_id'],
            'period_start' => '2026-11-01',
            'period_end' => '2026-11-30',
            'issued_at' => $defaults['issued_at'],
            'due_at' => $defaults['due_at'],
            'currency' => $defaults['currency'],
            'adjustment_amount' => '0',
            'adjustment_label' => null,
            'notes' => null,
            'locale' => null,
            'payment_purpose_template' => null,
            'act_note_enabled' => null,
            'act_note' => null,
            'show_contract' => null,
            'style' => null,
            'payment_note_enabled' => null,
            'payment_note' => null,
            'other_note_enabled' => null,
            'other_note' => null,
            'payment_sections' => array_map(fn (array $section) => ['requisite_set_id' => $section['requisite_set_id'], 'title' => trim((string) $section['title']) ?: null, 'show_title' => count($sections) > 1 || $section['show_title']], $sections),
            'items' => $items,
        ];
    }

    /**
     * Run the web app's requests as the owner, and get the rows they made, then rolled back.
     *
     * @param callable(): void $requests
     * @param int|null $after The last invoice's id before them.
     *
     * @return array<string, mixed>
     */
    private function asTheWebApp(callable $requests, ?int $after): array
    {
        DB::beginTransaction();

        try {
            $this->actingAs($this->owner);
            $requests();

            return $this->createdRows($after);
        } finally {
            DB::rollBack();
            App::setLocale('uk');
        }
    }

    /**
     * Get the rows of the invoices created after the id (theirs, their items' and their payment sections'), without
     * ids and the moments they were written at.
     *
     * @param int|null $after
     *
     * @return array<string, mixed>
     */
    private function createdRows(?int $after): array
    {
        $ids = DB::table('invoices')->where('id', '>', (int) $after)->pluck('id');
        $row = fn (object $row) => Arr::except((array) $row, ['id', 'invoice_id', 'created_at', 'updated_at']);

        return [
            'invoices' => DB::table('invoices')->whereIn('id', $ids)->orderBy('id')->get()->map($row)->all(),
            'invoice_items' => DB::table('invoice_items')->whereIn('invoice_id', $ids)->orderBy('position')->get()->map($row)->all(),
            'invoice_payment_sections' => DB::table('invoice_payment_sections')->whereIn('invoice_id', $ids)->orderBy('id')->get()->map($row)->all(),
        ];
    }

    /**
     * Get the rows of the tables a write of an invoice changes.
     *
     * @return array<string, mixed>
     */
    private function tables(): array
    {
        return [
            'invoices' => DB::table('invoices')->orderBy('id')->get()->map(fn ($row) => (array) $row)->all(),
            'invoice_items' => DB::table('invoice_items')->count(),
            'payments' => DB::table('payments')->count(),
            'clients' => Client::query()->withoutGlobalScopes()->count(),
            'contracts' => Contract::query()->withoutGlobalScopes()->count(),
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
