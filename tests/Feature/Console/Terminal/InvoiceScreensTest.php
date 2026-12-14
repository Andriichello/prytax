<?php

namespace Tests\Feature\Console\Terminal;

use Illuminate\Support\Facades\App;
use Laravel\Prompts\Key;
use Laravel\Prompts\Terminal;
use PHPUnit\Framework\Attributes\DataProvider;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\InvoiceScreen;
use PryTax\Console\Terminal\InvoiceText;
use PryTax\Console\Terminal\PlainInvoices;
use PryTax\Console\Terminal\TerminalApp;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class InvoiceScreensTest.
 *
 * The invoices' screens on fixed data: the tabs on the header's rule (the shown one marked without colour too, kept on
 * the help and the picker); the list's columns given up by priority as the width shrinks (the due date, then the
 * period, then the long status; a number never cut), its year headings, its filters with their counts, the empty
 * state of each filter, the cursor's row without colour, the panel only where it fits; an invoice's fields, items,
 * totals and receipts, scrolled whole where it doesn't fit, saying it goes on below; every frame exactly the
 * terminal's rows, in ASCII only ASCII and Cyrillic; and the help's sections of both screens.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class InvoiceScreensTest extends TestCase
{
    use TerminalFixtures;

    /**
     * Set up the test: in Ukrainian.
     *
     * @return void
     */
    protected function setUp(): void
    {
        parent::setUp();

        App::setLocale('uk');
    }

    /**
     * Test that the list and an invoice fill exactly the terminal, no line wider than it, and in ASCII write only
     * ASCII and Cyrillic, in each language.
     *
     * @param int $cols
     * @param int $rows
     * @param string $locale
     * @param bool $ascii
     *
     * @return void
     */
    #[DataProvider('sizes')]
    public function testFillsTheTerminalExactly(int $cols, int $rows, string $locale, bool $ascii): void
    {
        App::setLocale($locale);
        $app = $this->app($cols, $rows, $ascii, ['TERM' => 'xterm-256color', 'COLORTERM' => 'truecolor']);

        foreach ([TerminalApp::Invoices, TerminalApp::Invoice] as $screen) {
            $app->screen = $screen;
            $frame = $app->frame();

            $this->assertCount($rows, $frame, $screen);

            foreach ($frame as $index => $line) {
                $this->assertLessThanOrEqual($cols, Cells::width($line), "$screen, line $index: " . Cells::strip($line));

                if ($ascii) {
                    $this->assertMatchesRegularExpression('/^[\x20-\x7e\x{0400}-\x{04ff}]*$/u', Cells::strip($line), "$screen, line $index");
                }
            }
        }
    }

    /**
     * Get the sizes, languages and glyph sets.
     *
     * @return array<string, array{0: int, 1: int, 2: string, 3: bool}>
     */
    public static function sizes(): array
    {
        return [
            '200×50' => [200, 50, 'uk', false],
            '120×40, en' => [120, 40, 'en', false],
            '80×24 in ASCII' => [80, 24, 'uk', true],
            '120×40 in ASCII, en' => [120, 40, 'en', true],
            'the smallest, 60×15' => [60, 15, 'uk', false],
        ];
    }

    /**
     * Test that the header's rule carries the tabs, the shown one in reverse video without colour, on the list, on an
     * invoice, on the help over them and on the picker; and the overview's tab on the overview.
     *
     * @return void
     */
    public function testShowsTheTabsOnTheHeader(): void
    {
        $app = $this->app(80, 24);

        foreach ([TerminalApp::Invoices, TerminalApp::Invoice] as $screen) {
            $app->screen = $screen;
            $frame = $app->frame();

            $this->assertStringStartsWith('─ 1 Огляд ─ 2 Інвойси ─', Cells::strip($frame[1]));
            $this->assertStringContainsString("\e[7m\e[1m 2 Інвойси \e[22m", $frame[1]);
            $this->assertStringNotContainsString("\e[7m\e[1m 1 Огляд", $frame[1]);
        }

        $app->under = TerminalApp::Invoice;
        $app->screen = TerminalApp::Help;
        $this->assertStringContainsString("\e[7m\e[1m 2 Інвойси \e[22m", $app->frame()[1]);
        $app->screen = TerminalApp::Picker;
        $this->assertStringContainsString("\e[7m\e[1m 2 Інвойси \e[22m", $app->frame()[1]);

        $app->tab = 'overview';
        $app->screen = TerminalApp::Overview;
        $this->assertStringContainsString("\e[7m\e[1m 1 Огляд \e[22m", $app->frame()[1]);
    }

    /**
     * Test that the list shows the filters with their counts and the cursor's place, the year headings, every column
     * where they fit, the status in words, «прострочено з …» for an unpaid one past its due date, and a draft's
     * preview number.
     *
     * @return void
     */
    public function testShowsTheListWithEveryColumnWhereItFits(): void
    {
        $app = $this->app(130, 40);
        $lines = $this->text($app->frame());
        $all = implode("\n", $lines);

        $this->assertMatchesRegularExpression('/^  Усі 14   Неоплачені 4   Чернетки 2\s+4 \/ 14$/u', $lines[2]);
        $this->assertMatchesRegularExpression('/Номер\s+Клієнт\s+Період\s+Сума\s+Статус\s+Сплатити до$/u', $lines[3]);
        $this->assertStringContainsString('2026 · інвойсів: 10', $all);
        $this->assertStringContainsString('2025 · інвойсів: 4', $all);
        $this->assertMatchesRegularExpression('/› LS-2026-10-15-11 .*01\.10\.2026 – 15\.10\.2026\s+17 600\.00 EUR  ● прострочено з 29\.10\.2026  29\.10\.2026/u', $all);
        $this->assertMatchesRegularExpression('/BL-2026-11-30-14 .*11\.2026\s+3 460\.50 USD  ● чернетка\s+14\.12\.2026/u', $all);
        $this->assertMatchesRegularExpression('/без номера .*● чернетка/u', $all);
        $this->assertMatchesRegularExpression('/KS-2026-08-15-6 .*● скасовано/u', $all);
        $this->assertMatchesRegularExpression('/BL-2025-12-31-9 .*123 456\.78 USD  ● сплачено/u', $all);
    }

    /**
     * Test that as the width shrinks the list gives up the due date first, then the period, then the long status,
     * never a number, and shortens only the client's name.
     *
     * @return void
     */
    public function testGivesUpColumnsByPriority(): void
    {
        $line = fn (int $cols) => $this->text($this->app($cols, 24)->frame())[8];

        $this->assertMatchesRegularExpression('/LS-2026-10-15-11  Товариство з [^ ]*…\s+01\.10\.2026 – 15\.10\.2026\s+17 600\.00 EUR  ● прострочено з 29\.10\.2026  29\.10\.2026$/u', rtrim($line(120)));
        $this->assertMatchesRegularExpression('/LS-2026-10-15-11  Товариство[^…]*…\s+01\.10\.2026 – 15\.10\.2026\s+17 600\.00 EUR  ● прострочено з 29\.10\.2026$/u', rtrim($line(110)));
        $this->assertMatchesRegularExpression('/LS-2026-10-15-11  Товариство[^…]*…\s+17 600\.00 EUR  ● прострочено з 29\.10\.2026$/u', rtrim($line(100)));
        $this->assertMatchesRegularExpression('/LS-2026-10-15-11  Товариство[^…]*…\s+17 600\.00 EUR  ● прострочено з 29\.10\.2026$/u', rtrim($line(80)));
        $this->assertMatchesRegularExpression('/LS-2026-10-15-11  Товар[^…]*…\s+17 600\.00 EUR  ● прострочено$/u', rtrim($line(60)));
    }

    /**
     * Test that each filter shows its invoices, and says so when it has none.
     *
     * @return void
     */
    public function testFiltersTheListAndSaysWhenEmpty(): void
    {
        $app = $this->app(80, 24);
        $app->filter = 'drafts';
        $app->invoice = 100;
        $all = implode("\n", $this->text($app->frame()));

        $this->assertStringContainsString('1 / 2', $all);
        $this->assertStringNotContainsString('LS-2026-10-15-11', $all);
        $this->assertStringContainsString('без номера', $all);

        $app->invoices = $this->invoicesFixture(true);

        foreach (['all' => 'Інвойсів ще немає.', 'unpaid' => 'Неоплачених інвойсів немає.', 'drafts' => 'Чернеток немає.'] as $filter => $empty) {
            $app->filter = $filter;
            $lines = $this->text($app->frame());

            $this->assertSame($empty, trim($lines[4]), $filter);
            $this->assertStringContainsString('Усі 0   Неоплачені 0   Чернетки 0', $lines[2]);
            $this->assertStringNotContainsString('enter', $lines[23]);
        }
    }

    /**
     * Test that drafts showing the same preview number (the next one, which only the first frozen takes) show none in
     * the list and the plain table, while a title still writes it out.
     *
     * @return void
     */
    public function testShowsNoNumberForDraftsSharingAPreview(): void
    {
        $app = $this->app(120, 40);
        $app->filter = 'drafts';
        $app->invoice = 100;
        $alone = implode("\n", $this->text($app->frame()));
        $this->assertMatchesRegularExpression('/BL-2026-11-30-14 +Brightline/u', $alone);

        foreach ($app->invoices['years'] as &$year) {
            foreach ($year['invoices'] as &$invoice) {
                if ($invoice['id'] === 92) {
                    $invoice = [...$invoice, 'number' => 'BL-2026-11-30-14', 'is_preview' => true, 'source' => 'generated'];
                }
            }
        }
        unset($year, $invoice);

        $shared = implode("\n", $this->text($app->frame()));
        // The panel's title still writes it out
        $this->assertDoesNotMatchRegularExpression('/BL-2026-11-30-14 +Brightline/u', $shared);
        $this->assertSame(2, preg_match_all('/без номера +(Brightline|Nordwave).*● чернетка/u', $shared));
        $this->assertStringNotContainsString('BL-2026-11-30-14', implode("\n", PlainInvoices::lines($app->invoices)));

        $app->screen = TerminalApp::Invoice;
        $this->assertStringContainsString('чернетка, наступний номер BL-2026-11-30-14', implode("\n", $this->text($app->frame())));
    }

    /**
     * Test that the cursor's row is told apart without colour: reverse video and the cursor's marker; the list
     * scrolls to keep it in view with its year's heading.
     *
     * @return void
     */
    public function testShowsTheCursorWithoutColourAndScrollsToIt(): void
    {
        $app = $this->app(80, 15);
        $frame = $app->frame();

        $this->assertStringStartsWith(" \e[7m\e[1m›\e[22m LS-2026-10-15-11", $frame[8]);
        $this->assertDoesNotMatchRegularExpression('/\e\[(3|4|9)\d(;|m)|\e\[38;/', implode('', $frame));

        $app->invoice = 90;
        $lines = $this->text($app->frame());

        $this->assertSame('2025 · інвойсів: 4', trim($lines[12]));
        $this->assertStringStartsWith(' › BL-2025-12-31-9', $lines[13]);
    }

    /**
     * Test that the panel describes the selected invoice (items, total, received, left to pay, file name) where it
     * fits beside the list with its period, and isn't drawn where it doesn't.
     *
     * @return void
     */
    public function testShowsThePanelWhereItFits(): void
    {
        $wide = implode("\n", $this->text($this->app(160, 40)->frame()));

        $this->assertStringContainsString('│ Позиції', $wide);
        $this->assertMatchesRegularExpression('/│ Разом\s+17 600\.00 EUR/u', $wide);
        $this->assertMatchesRegularExpression('/│ Отримано\s+7 600\.00 EUR/u', $wide);
        $this->assertMatchesRegularExpression('/│ Залишок\s+10 000\.00 EUR/u', $wide);
        $this->assertMatchesRegularExpression('/│   86\.5 год × 45\.00\s+3 892\.50/u', $wide);
        $this->assertMatchesRegularExpression('/│ Kovalenko_Olena_Invoice_2026_10_LS-2026-10-15-11\.pdf|│ Kovalenko_Olena_Invoice_2026_10_\n.*│ LS-2026-10-15-11\.pdf/u', $wide);

        $this->assertStringNotContainsString('│', implode("\n", $this->text($this->app(120, 40)->frame())));

        // At the smallest height the panel keeps the number and the totals, cutting the items with how many more
        $short = implode("\n", $this->text($this->app(160, 15)->frame()));
        $this->assertMatchesRegularExpression('/│ Разом\s+17 600\.00 EUR/u', $short);
        $this->assertMatchesRegularExpression('/│ LS-2026-10-15-11\n.*│\s+·\s+● прострочено з 29\.10\.2026/u', $short);
    }

    /**
     * Test that an invoice shows its heading, fields, items, totals and receipts (a refund marked), and fits without
     * scrolling where it can.
     *
     * @return void
     */
    public function testShowsAnInvoice(): void
    {
        $app = $this->app(120, 40);
        $app->screen = TerminalApp::Invoice;
        $lines = $this->text($app->frame());
        $all = implode("\n", $lines);

        $this->assertSame('LS-2026-10-15-11 · ● надіслано · прострочено з 29.10.2026', trim($lines[2]));
        $this->assertMatchesRegularExpression('/Договір\s+Service Agreement dated April 13, 2023/u', $all);
        $this->assertMatchesRegularExpression('/Сплатити до\s+29\.10\.2026/u', $all);
        $this->assertMatchesRegularExpression('/Рахунок\s+Wise EUR · рахунок для надходжень від клієнтів/u', $all);
        $this->assertMatchesRegularExpression('/1\. IT services in accordance/u', $all);
        $this->assertMatchesRegularExpression('/3 шт\. × 12\.50\s+37\.50/u', $all);
        $this->assertMatchesRegularExpression('/Залишок\s+10 000\.00 EUR/u', $all);
        $this->assertMatchesRegularExpression('/04\.11\.2026  2 500\.00 EUR   48\.1234  120 308\.50 \(повернення\)/u', $all);
        $this->assertStringNotContainsString('Далі нижче', $all);
        $this->assertStringNotContainsString('гортати', $lines[39]);

        // The items' amounts and the totals stand in one column, the body as wide as it reads well (not the window)
        $end = fn (string $pattern) => (function () use ($lines, $pattern) {
            foreach ($lines as $line) {
                if (preg_match($pattern, $line, $match, PREG_OFFSET_CAPTURE)) {
                    return mb_strwidth(substr($line, 0, $match[1][1] + strlen($match[1][0])));
                }
            }

            $this->fail("No line matches $pattern.");
        })();
        $this->assertSame($end('/Разом\s+(17.600\.00)/u'), $end('/× 45\.00\s+(3.892\.50)/u'));
        $this->assertSame($end('/Разом\s+(17.600\.00)/u'), $end('/Залишок\s+(10.000\.00)/u'));
        $this->assertLessThanOrEqual(1 + InvoiceScreen::WIDTH, $end('/Разом\s+17.600\.00( EUR)/u'));

        $app->invoice = 100;
        $draft = $this->text($app->frame());
        // A title writes a draft's preview number out; a draft has no file
        $this->assertSame('чернетка, наступний номер BL-2026-11-30-14 · ● чернетка', trim($draft[2]));
        $this->assertStringNotContainsString('Файл', implode("\n", $draft));
    }

    /**
     * Test that an invoice taller than the window scrolls as one, its last line saying it goes on below until its end
     * is in view; nothing but the client's name is cut at 60 columns, a long file name is broken.
     *
     * @return void
     */
    public function testScrollsAnInvoiceWholeWhenShort(): void
    {
        $app = $this->app(60, 15);
        $app->screen = TerminalApp::Invoice;
        $lines = $this->text($app->frame());

        $this->assertSame('Далі нижче', trim($lines[13]));
        $this->assertStringContainsString('гортати', $lines[14]);
        $this->assertMatchesRegularExpression('/^ Клієнт\s+Товариство з обмеженою відповідальністю «Дуж…$/u', $lines[4]);

        $app->invoiceScroll = 6;
        $all = implode("\n", $this->text($app->frame()));
        $this->assertMatchesRegularExpression('/Файл\s+Kovalenko_Olena_Invoice_2026_10_LS-2026-10-\n\s+15-11\.pdf/u', $all);

        $app->invoiceScroll = PHP_INT_MAX >> 1;
        $lines = $this->text($app->frame());
        $this->assertSame('', trim($lines[13]));
        $this->assertStringContainsString('(повернення)', implode("\n", $lines));
        $this->assertStringNotContainsString('…', implode("\n", $lines));
    }

    /**
     * Test that a file name is broken after its separators where it can, else within a word, never cut.
     *
     * @return void
     */
    public function testBreaksAFileNameWithoutCuttingIt(): void
    {
        $this->assertSame(['Kovalenko_Olena_', 'Invoice.pdf'], InvoiceText::fileLines('Kovalenko_Olena_Invoice.pdf', 20));
        $this->assertSame(['abcdefghij', 'klmno.pdf'], InvoiceText::fileLines('abcdefghijklmno.pdf', 10));
        $this->assertSame(['short.pdf'], InvoiceText::fileLines('short.pdf', 20));
    }

    /**
     * Test that the help lists the keys of the list and of an invoice, and the tabs, and still fits 120×40.
     *
     * @return void
     */
    public function testListsTheInvoicesKeysInTheHelp(): void
    {
        $app = $this->app(120, 40);
        $app->under = TerminalApp::Invoices;
        $app->screen = TerminalApp::Help;
        $top = $this->text($app->frame());
        $app->handle(Key::END[0]);
        $all = implode("\n", [...$top, ...$this->text($app->frame())]);

        $this->assertMatchesRegularExpression('/Tab  Shift\+Tab\s+фільтр: усі, неоплачені, чернетки/u', $all);
        $this->assertMatchesRegularExpression('/Esc  ←  h\s+назад до інвойсів/u', $all);
        $this->assertMatchesRegularExpression('/n\s+новий інвойс: позиції останнього інвойсу клієнта/u', $all);
        $this->assertMatchesRegularExpression('/s\s+позначити надісланим, з датою/u', $all);
        $this->assertMatchesRegularExpression('/1  2\s+вкладки: огляд, інвойси/u', $all);
        $this->assertStringContainsString('Ctrl+D', $all);
        // Without changes allowed (a source that doesn't write), the help says they are off and where an owner allows them
        $this->assertStringContainsString('Зміни вимкнено: власник дозволяє їх у Налаштування → Інтеграції → Термінал.', implode(' ', $top));
        $this->assertStringContainsString('гортати', $top[39]);
    }

    /**
     * Get the app on the fixed data, on the list (the cursor on an overdue invoice paid in part), at the size.
     *
     * @param int $cols
     * @param int $rows
     * @param bool $ascii
     * @param array<string, string> $env
     *
     * @return TerminalApp
     */
    private function app(int $cols, int $rows, bool $ascii = false, array $env = ['NO_COLOR' => '1']): TerminalApp
    {
        $source = $this->sourceFixture(3);
        $app = new TerminalApp($source, new Terminal, new BufferedOutput(decorated: true), 1, 'auto', $ascii, $env);
        $app->profiles = $source->profiles();
        $app->overview = $source->overview(1);
        $app->invoices = $this->invoicesFixture();
        $app->invoiceDetails = [97 => $this->invoiceFixture(97, 3), 100 => $this->invoiceFixture(100, 0)];
        $app->tab = 'invoices';
        $app->screen = TerminalApp::Invoices;
        $app->invoice = 97;
        $app->size = [$cols, $rows];

        return $app;
    }

    /**
     * Get the frame's lines without escape codes, the amounts' narrow no-break spaces as plain ones.
     *
     * @param list<string> $frame
     *
     * @return list<string>
     */
    private function text(array $frame): array
    {
        return array_map(fn (string $line) => str_replace("\u{202F}", ' ', Cells::strip($line)), $frame);
    }
}
