<?php

namespace Tests\Feature\Console\Terminal;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\App;
use Illuminate\Support\Facades\DB;
use Laravel\Prompts\Key;
use Laravel\Prompts\Prompt;
use Laravel\Prompts\Terminal;
use PHPUnit\Framework\Attributes\DataProvider;
use PryTax\Console\Commands\Terminal as TerminalCommand;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\FooterQuestion;
use PryTax\Console\Terminal\FormCancelled;
use PryTax\Console\Terminal\FormPrompts;
use PryTax\Console\Terminal\Glyphs;
use PryTax\Console\Terminal\InvoiceData;
use PryTax\Console\Terminal\InvoicesData;
use PryTax\Console\Terminal\NewInvoice;
use PryTax\Console\Terminal\NewInvoiceForm;
use PryTax\Console\Terminal\QuarterScreen;
use PryTax\Console\Terminal\QuarterTaxes;
use PryTax\Console\Terminal\TerminalApp;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Console\Terminal\TerminalText;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\ActsInProfiles;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class NothingCutTest.
 *
 * A guard over every screen of the full-screen app (the overview with a quarter selected and with a range, at each
 * cursor; a quarter and a range's quarter, at each scroll, with tax lines of every kind, the cursor on each of them
 * with its `p`, `u`, `P` and `D` keys and each of their questions on the footer, what they did and their refusals;
 * the list of invoices in each filter, at each cursor, and
 * empty, with its panel where wide; an invoice of each kind, at each scroll, with its write keys, each of their
 * questions on the footer, a date refused there, a write's refusal and what a write did; the picker; the help, at each
 * scroll), with every key a screen can show (`+` and `p` for a receipt, `d` for the PDF) and what a receipt says, at
 * every size from the smallest up to a wide one, in each language, in Unicode and ASCII, without colour: no
 * text is cut with the ellipsis but a person's or a company's name, so no number, date, heading or sentence is ever
 * shown in part.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class NothingCutTest extends TestCase
{
    use ActsInProfiles;
    use RefreshDatabase;
    use TerminalFixtures;

    /**
     * The frames with a question on the footer, by their names.
     *
     * @var list<string>
     */
    private array $asked = [];

    /**
     * Test that a new invoice's form of the lines of the last one (which invoice it repeats, its lines, each line's
     * question, the summary with every line and its question) cuts nothing at 60×15, in both languages, with long
     * descriptions and a word longer than a line: they wrap.
     *
     * @return void
     */
    public function testCutsNothingInTheLinesFormWithLongDescriptions(): void
    {
        $this->travelTo('2026-12-05 10:00:00');
        $profile = $this->createProfile(attributes: ['full_name' => 'Коваленко Олена Петрівна']);
        $account = $this->createAccount($profile);
        [, , $template] = $this->createClientWithWorkTypes($profile, $account, ['name' => 'Brightline Labs Limited Liability Company of Delaware']);
        DB::table('invoice_items')->where('invoice_id', $template->id)->where('position', 1)->update(['description' => 'Software development services in accordance with the Service Agreement No. 2023/04-13 dated April 13, 2023, including code review, architecture and deployment']);
        DB::table('invoice_items')->where('invoice_id', $template->id)->where('position', 2)->update(['description' => 'Support https://example.com/projects/core-api/maintenance/monthly-retainer-2026']);
        $this->turnTerminalOn($this->userOf($profile->organization), writes: true);

        foreach (['uk', 'en'] as $locale) {
            App::setLocale($locale);
            Prompt::fake([Key::ENTER, '8', Key::ENTER, '1', Key::ENTER, Key::ESCAPE]);
            Prompt::terminal()->shouldReceive('cols')->andReturn(60);
            Prompt::terminal()->shouldReceive('lines')->andReturn(15);

            try {
                FormPrompts::run(fn () => (new NewInvoiceForm(new NewInvoice(TerminalSession::open(null), $profile)))->run());
                $this->fail('The form went on after Esc.');
            } catch (FormCancelled) {
                // Left at the summary's question
            }

            $form = Prompt::strippedContent();

            foreach (explode("\n", $form) as $line) {
                $this->assertLessThanOrEqual(60, mb_strwidth($line), "$locale: $line");
                $this->assertStringNotContainsString('…', $line, $locale);
            }

            $this->assertStringContainsString('deployment', $form, $locale);
            $this->assertStringContainsString('monthly-retainer-2026', str_replace("\n", '', preg_replace('/\n +/u', '', $form)), $locale);
            $this->assertStringContainsString('Delaware', $form, $locale);
            $this->assertMatchesRegularExpression('/^ (Разом|Total) +435\.00 USD$/mu', $form, $locale);
        }
    }

    /**
     * Test that no screen cuts anything but a name, at the size, in the language and glyph set.
     *
     * @param int $cols
     * @param int $rows
     * @param string $locale
     * @param bool $ascii
     *
     * @return void
     */
    #[DataProvider('cases')]
    public function testCutsNothingButNames(int $cols, int $rows, string $locale, bool $ascii): void
    {
        App::setLocale($locale);
        $app = $this->app($cols, $rows, $ascii);
        $names = $this->names($app, $ascii);
        $ellipsis = $ascii ? '...' : '…';

        $frames = $this->frames($app);

        foreach ($frames as $screen => $frame) {
            $this->assertCount($rows, $frame, $screen);

            foreach ($frame as $index => $line) {
                $text = Cells::strip($line);
                // In ASCII a bar's empty part is dots (the cap's): not a cut
                $bars = $ascii ? (string) preg_replace('/(?<=^|\s)[#.]{4,}(?=\s|$)/', '', $text) : $text;

                $this->assertLessThanOrEqual($cols, Cells::width($text), "$screen, line $index: $text");
                $this->assertSame([], $this->cuts($bars, $ellipsis, $names), "$screen, line $index: $text");
            }
        }

        $this->assertNotEmpty($this->asked);

        // A question's keys are never left out: they end its last line, the footer's
        foreach ($this->asked as $screen) {
            $this->assertMatchesRegularExpression('/ (enter|y) \S+  esc \S+$| (enter|y)\/esc$/u', rtrim(Cells::strip($frames[$screen][$rows - 1])), $screen);
        }
    }

    /**
     * Get the sizes, languages and glyph sets.
     *
     * @return array<string, array{0: int, 1: int, 2: string, 3: bool}>
     */
    public static function cases(): array
    {
        $cases = [];

        foreach ([[60, 15], [66, 20], [72, 20], [80, 24], [100, 30], [120, 40], [160, 15], [160, 40]] as [$cols, $rows]) {
            foreach (['uk', 'en'] as $locale) {
                foreach ([false, true] as $ascii) {
                    $cases["{$cols}×$rows, $locale" . ($ascii ? ', ASCII' : '')] = [$cols, $rows, $locale, $ascii];
                }
            }
        }

        return $cases;
    }

    /**
     * Get the frames of every screen, at each cursor or scroll where it moves.
     *
     * @param TerminalApp $app
     *
     * @return array<string, list<string>>
     */
    private function frames(TerminalApp $app): array
    {
        $frames = [];

        foreach ([null, 'range'] as $range) {
            foreach (range(0, 7) as $cursor) {
                $app->cursor = $cursor;
                $app->anchor = $range === null ? null : max(0, $cursor - 2);
                $app->offset = 0;
                $frames['overview' . ($range === null ? '' : ', a range') . ", cursor $cursor"] = $app->frame();
            }
        }

        foreach (['a quarter' => [[2026, 3]], 'a range' => [[2026, 1], [2026, 2], [2026, 3]]] as $name => $opened) {
            $app->screen = TerminalApp::Quarter;
            $app->opened = $opened;

            foreach (range(0, 60) as $scroll) {
                $app->scroll = $scroll;
                $frames["$name, scroll $scroll"] = $app->frame();
            }

            // The tax lines' cursor on each line (Tab), each line's question, and the quarter's own
            $app->scroll = $app->taxLine = 0;
            $quarters = $app->openedQuarters();
            $text = TerminalText::of($quarters[0]['profile']);
            $account = ['id' => 3, 'name' => 'ПриватБанк ФОП · рахунок для сплати податків', 'currency' => 'UAH', 'primary' => true];

            foreach (QuarterScreen::taxLinesOf($quarters) as $index => $line) {
                $frames["$name, tax line $index"] = $app->frame();
                $question = QuarterTaxes::payable($line) ? QuarterTaxes::payQuestion($line, $account, $text, $app->style) : QuarterTaxes::undoQuestion($line, $text, $app->style);
                $app->question = QuarterTaxes::payable($line) ? FooterQuestion::date($question, '2026-12-05', fn () => null) : FooterQuestion::confirm($question, fn () => null);
                $frames["$name, tax line $index, its question"] = $app->frame();
                $this->asked[] = "$name, tax line $index, its question";
                $app->question = null;
                $app->notice = trans('terminal.taxes.paid', ['line' => QuarterTaxes::describe($line, $text, $app->style), 'date' => '05.12.2026']);
                $frames["$name, tax line $index, paid"] = $app->frame();
                $app->notice = null;
                $app->handle(Key::TAB);
            }

            $last = $quarters[array_key_last($quarters)];
            $unpaid = QuarterTaxes::unpaid($last);
            $said = [
                'pay all' => QuarterTaxes::payAllQuestion($last, $unpaid, $account, $text),
                'file' => QuarterTaxes::fileQuestion($last, $text),
            ];

            foreach ($said as $what => $question) {
                // The declaration submitted can't be taken back: only `y` does it, and Enter says so
                $app->question = FooterQuestion::date($question, '2026-12-05', fn () => null, $what === 'file');
                $frames["$name, $what"] = $app->frame();
                $this->asked[] = "$name, $what";

                if ($what === 'file') {
                    $app->question->handle(Key::ENTER);
                    $frames["$name, $what, enter"] = $app->frame();
                    $this->asked[] = "$name, $what, enter";
                }

                $app->question = null;
            }

            foreach ([
                'paid all' => trans('terminal.taxes.paid_all', ['count' => count($unpaid), 'totals' => QuarterTaxes::totals($unpaid, $text), 'date' => '05.12.2026']) . ' ' . QuarterTaxes::stillToPay($last, $text),
                'role' => TerminalText::roleRefuses('declaration', 'accountant'),
                'paid some' => trans('terminal.taxes.paid_some', ['done' => 3, 'count' => count($unpaid), 'line' => QuarterTaxes::describe($unpaid[1], $text, $app->style), 'message' => trans('This tax of the receipt is paid already: change that payment instead.')]),
                'not fileable' => trans('terminal.taxes.cant_clear', ['quarter' => $text->quarter(3, 2026), 'status' => trans('terminal.declaration.status.submitted')]),
                'foreign' => trans('terminal.taxes.foreign_account', ['account' => 'Monobank ФОП USD', 'currency' => 'USD']),
                'one quarter' => trans('terminal.taxes.one_quarter', ['key' => 'P']),
            ] as $what => $message) {
                $app->message = $message;
                $frames["$name, $what"] = $app->frame();
                $app->message = null;
            }
        }

        $app->tab = 'invoices';
        $app->screen = TerminalApp::Invoices;

        foreach (['all', 'unpaid', 'drafts'] as $filter) {
            $app->filter = $filter;

            foreach (array_column(InvoicesData::shown($app->invoices, $filter), 'id') as $invoice) {
                $app->invoice = $invoice;
                $app->invoiceOffset = 0;
                $frames["invoices, $filter, invoice $invoice"] = $app->frame();
            }
        }

        $invoices = $app->invoices;
        $app->invoices = $this->invoicesFixture(true);
        $frames['invoices, none'] = $app->frame();
        $app->invoices = $invoices;
        $app->screen = TerminalApp::Invoice;

        foreach (array_keys($app->invoiceDetails) as $invoice) {
            $app->invoice = $invoice;

            foreach (range(0, 40) as $scroll) {
                $app->invoiceScroll = $scroll;
                $frames["invoice $invoice, scroll $scroll"] = $app->frame();
            }

            // Each write's question, a date refused in place, a refusal and what a write did
            foreach (['z', 'Z', 's', 'x', Key::DELETE] as $key) {
                $app->handle($key);
                $frames["invoice $invoice, question $key"] = $app->frame();

                if ($app->question !== null) {
                    $this->asked[] = "invoice $invoice, question $key";
                }

                $app->question = null;
            }

            $app->handle('s');
            array_map($app->handle(...), [Key::CTRL_U, ...str_split('32.13.2026'), Key::ENTER]);
            $frames["invoice $invoice, a date refused"] = $app->frame();
            array_map($app->handle(...), [Key::CTRL_U, ...str_split('06.12.2099'), Key::ENTER]);
            $frames["invoice $invoice, a date after today refused"] = $app->frame();

            if ($app->question !== null) {
                array_push($this->asked, "invoice $invoice, a date refused", "invoice $invoice, a date after today refused");
            }

            $app->question = null;
            $app->message = TerminalText::roleRefuses('change_invoice', 'accountant');
            $frames["invoice $invoice, the role refuses"] = $app->frame();
            $app->message = null;
            $app->notice = trans('terminal.pdf.saved_fallback', ['folder' => '/home/olena/Documents/Invoices/Brightline Labs LLC/2026', 'path' => '/srv/prytax/storage/app/terminal/saved/Kovalenko_Olena_Invoice_2026_10_LS-2026-10-15-11.pdf']);
            $frames["invoice $invoice, saved elsewhere"] = $app->frame();
            $app->notice = TerminalCommand::savedNotice(['/var/folders/x7/kq2n0w4j1v5g3c8h9d6f0000gn/T/prytax-terminal.Xy12Ab/Kovalenko_Olena_Invoice_2026_10_LS-2026-10-15-11.pdf']);
            $frames["invoice $invoice, left in a temporary folder"] = $app->frame();
            $app->notice = null;
            $app->message = TerminalApp::whyNot('cancel', ['status' => 'sent', 'received' => '100.00', 'outstanding' => '12400.00']);
            $frames["invoice $invoice, a key its receipts don't allow"] = $app->frame();
            $app->message = TerminalApp::whyNot('unfreeze', ['status' => 'cancelled', 'received' => '0.00', 'outstanding' => null]);
            $frames["invoice $invoice, a key its status doesn't allow"] = $app->frame();
            $app->message = null;
            $app->message = trans('terminal.app.refused', ['message' => trans('The invoice has :amount :currency of receipts: move them to the invoice, which replaces it, before cancelling it.', ['amount' => '12500.00', 'currency' => 'USD'])]);
            $frames["invoice $invoice, a refusal of the API"] = $app->frame();
            $app->message = trans('terminal.app.refused', ['message' => trans('terminal.new_invoice.web_only', ['reason' => trans('terminal.new_invoice.reasons.charge_types')])]);
            $frames["invoice $invoice, a refusal"] = $app->frame();
            $app->message = null;
            $app->notice = trans('terminal.app.done.send', ['number' => 'LS-2026-10-15-11', 'date' => '05.12.2026']);
            $frames["invoice $invoice, done"] = $app->frame();
            $app->notice = $this->receiptRecorded();
            $frames["invoice $invoice, a receipt recorded"] = $app->frame();
            $app->notice = null;
            $app->message = trans('terminal.app.refused', ['message' => trans('terminal.receipt.locked', ['quarter' => trans('terminal.quarter_of_year', ['number' => 3, 'roman' => 'III', 'year' => 2026])])]);
            $frames["invoice $invoice, a receipt refused"] = $app->frame();
            $app->message = null;
        }

        // A receipt without an invoice said on the overview, and its invoice not marked paid
        $app->tab = 'overview';
        $app->screen = TerminalApp::Overview;
        $app->notice = $this->receiptRecorded();
        $frames['overview, a receipt recorded'] = $app->frame();
        $app->notice = null;
        $app->message = $this->receiptRecorded(false) . ' ' . trans('terminal.receipt.not_marked', ['number' => 'LS-2026-10-15-11', 'message' => trans('terminal.errors.read_only')]);
        $frames['overview, an invoice not marked paid'] = $app->frame();
        $app->message = null;

        $app->tab = 'overview';
        $app->screen = TerminalApp::Picker;
        $frames['picker'] = $app->frame();
        $app->under = TerminalApp::Quarter;
        $app->screen = TerminalApp::Help;

        foreach (range(0, 30) as $scroll) {
            $app->helpScroll = $scroll;
            $frames["help, scroll $scroll"] = $app->frame();
        }

        return $frames;
    }

    /**
     * Get what a recorded receipt says on the footer, at its longest: a large amount, its UAH, the invoice paid.
     *
     * @param bool $paid
     *
     * @return string
     */
    private function receiptRecorded(bool $paid = true): string
    {
        $said = trans('terminal.receipt.recorded', ['amount' => '123 456.78 USD', 'date' => '05.12.2026', 'uah' => '5 123 456.78 UAH']);

        return $paid ? $said . ' ' . trans('terminal.receipt.marked_paid', ['number' => 'LS-2026-10-15-11']) : $said;
    }

    /**
     * Get each cut in the line which doesn't end a name: the text before its ellipsis.
     *
     * @param string $line
     * @param string $ellipsis
     * @param list<string> $names
     *
     * @return list<string>
     */
    private function cuts(string $line, string $ellipsis, array $names): array
    {
        $cuts = [];
        $offset = 0;

        while (($position = mb_strpos($line, $ellipsis, $offset)) !== false) {
            $before = rtrim(mb_substr($line, 0, $position));
            $offset = $position + mb_strlen($ellipsis);
            $isName = false;

            foreach ($names as $name) {
                for ($length = mb_strlen($name) - 1; $length > 0 && !$isName; $length--) {
                    $prefix = rtrim(mb_substr($name, 0, $length));
                    $start = mb_strlen($before) - mb_strlen($prefix);
                    $isName = $prefix !== '' && str_ends_with($before, $prefix) && ($start === 0 || mb_substr($before, $start - 1, 1) === ' ');
                }
            }

            if (!$isName) {
                $cuts[] = $before . $ellipsis;
            }
        }

        return $cuts;
    }

    /**
     * Get the names which may be shortened: the ФОП's and the clients', as the frame writes them.
     *
     * @param TerminalApp $app
     * @param bool $ascii
     *
     * @return list<string>
     */
    private function names(TerminalApp $app, bool $ascii): array
    {
        $names = [
            ...array_column($app->profiles, 'full_name'),
            ...array_column($app->profiles, 'short_name'),
            $app->overview['profile']['full_name'],
            $app->overview['profile']['short_name'],
        ];

        foreach ($app->quarters as $quarter) {
            $names = [...$names, ...array_column($quarter['receipts'], 'client')];

            foreach ($quarter['taxes'] ?? [] as $line) {
                $names[] = $line['receipt']['client_name'] ?? $line['receipt']['invoice_number'] ?? null;
            }
        }

        $names = array_filter($names);

        foreach (InvoicesData::shown($app->invoices, 'all') as $invoice) {
            $names[] = $invoice['client']['name'];
        }

        return array_values(array_unique(array_map(fn (string $name) => $ascii ? Glyphs::asciiOf($name) : $name, $names)));
    }

    /**
     * Get the app on the fixed overview, quarters (a dozen receipts each), invoices and invoices opened (a draft, an
     * overdue one with receipts and a refund, an uploaded one without a number, a paid one of a large total), at the
     * size.
     *
     * @param int $cols
     * @param int $rows
     * @param bool $ascii
     *
     * @return TerminalApp
     */
    private function app(int $cols, int $rows, bool $ascii): TerminalApp
    {
        $source = $this->writingSourceFixture(3);
        $app = new TerminalApp($source, new Terminal, new BufferedOutput(decorated: true), 1, 'auto', $ascii, ['NO_COLOR' => '1']);
        $app->profiles = $source->profiles();
        $app->overview = $source->overview(1);
        $app->quarters = [
            '2026-1' => $this->quarterFixture(2026, 1, 4, true),
            '2026-2' => $this->quarterFixture(2026, 2, 3, true),
            '2026-3' => $this->quarterFixture(2026, 3, 12, true),
        ];
        $app->invoices = $source->invoices(1);
        $app->invoiceDetails = [100 => $this->invoiceFixture(100, 0), 97 => $this->invoiceFixture(97, 6), 92 => $this->invoiceFixture(92, 1), 90 => $this->invoiceFixture(90, 2)];

        // Every key offered (its writes, a receipt, the PDF), so its key and question are drawn whatever the status
        foreach ($app->invoiceDetails as $id => $invoice) {
            $app->invoiceDetails[$id]['actions'] = InvoiceData::ACTIONS;
        }

        $app->size = [$cols, $rows];

        return $app;
    }
}
