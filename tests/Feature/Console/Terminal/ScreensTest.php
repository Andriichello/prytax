<?php

namespace Tests\Feature\Console\Terminal;

use Illuminate\Support\Facades\App;
use Laravel\Prompts\Key;
use Laravel\Prompts\Terminal;
use PHPUnit\Framework\Attributes\DataProvider;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\Chart;
use PryTax\Console\Terminal\OverviewScreen;
use PryTax\Console\Terminal\Style;
use PryTax\Console\Terminal\TerminalApp;
use Symfony\Component\Console\Output\BufferedOutput;
use Tests\Concerns\TerminalFixtures;
use Tests\TestCase;

/**
 * Class ScreensTest.
 *
 * The full-screen app's screens on fixed data, at 120×40, 80×24 and 200×50, in Unicode and ASCII, without colour and
 * in 24-bit: every frame is exactly the terminal's rows, no line is wider than it, and the key content is there (the
 * table, the panel only when it fits, the quarter's declaration and receipts, the picker, the help); under 60×15 one
 * line asks for a larger window.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Feature\Console\Terminal
 */
class ScreensTest extends TestCase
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
     * Test that each screen fills exactly the terminal, no line wider than it, in every size and glyph set.
     *
     * @param int $cols
     * @param int $rows
     * @param bool $ascii
     * @param string $colorTerm
     *
     * @return void
     */
    #[DataProvider('sizes')]
    public function testFillsTheTerminalExactly(int $cols, int $rows, bool $ascii, string $colorTerm): void
    {
        $app = $this->app($cols, $rows, $ascii, ['TERM' => 'xterm-256color', 'COLORTERM' => $colorTerm]);

        foreach ([TerminalApp::Overview, TerminalApp::Quarter, TerminalApp::Picker, TerminalApp::Help] as $screen) {
            $app->screen = $screen;
            $frame = $app->frame();

            $this->assertCount($rows, $frame, $screen);

            foreach ($frame as $index => $line) {
                $this->assertLessThanOrEqual($cols, Cells::width($line), "$screen, line $index: " . Cells::strip($line));
            }

            if ($ascii) {
                $this->assertMatchesRegularExpression('/^[\x20-\x7e\x{0400}-\x{04ff}]*$/u', Cells::strip(implode('', $frame)), $screen);
            }
        }
    }

    /**
     * Get the sizes, glyph sets and colour depths.
     *
     * @return array<string, array{0: int, 1: int, 2: bool, 3: string}>
     */
    public static function sizes(): array
    {
        return [
            '120×40' => [120, 40, false, 'truecolor'],
            '80×24' => [80, 24, false, ''],
            '200×50' => [200, 50, false, 'truecolor'],
            '120×40 in ASCII' => [120, 40, true, ''],
            '80×24 in ASCII' => [80, 24, true, 'truecolor'],
            'the smallest, 60×15' => [60, 15, false, ''],
        ];
    }

    /**
     * Test that in ASCII every screen (the overview with its panel, a quarter, the picker, the help, too small) writes
     * only ASCII and Cyrillic letters, in each language: no dash, dot, times sign, quote, ellipsis or narrow no-break
     * space of the texts and the money format.
     *
     * @param string $locale
     *
     * @return void
     */
    #[DataProvider('locales')]
    public function testWritesOnlyAsciiAndCyrillicInAscii(string $locale): void
    {
        App::setLocale($locale);
        $app = $this->app(120, 40, true, ['TERM' => 'xterm-256color', 'COLORTERM' => 'truecolor']);
        $app->anchor = 1;
        $app->quarters = ['2026-3' => $this->quarterFixture(2026, 3, 30)];
        $app->opened = [[2026, 3]];
        $frames = [];

        foreach ([TerminalApp::Overview, TerminalApp::Quarter, TerminalApp::Picker, TerminalApp::Help] as $screen) {
            $app->screen = $screen;
            $frames[$screen] = $app->frame();
        }

        $app->size = [50, 12];
        $frames['too small'] = $app->frame();
        $this->assertStringContainsString('60x15', Cells::strip(implode('', $frames['too small'])));
        $this->assertStringContainsString('#', Cells::strip(implode('', $frames[TerminalApp::Overview])));

        foreach ($frames as $screen => $frame) {
            foreach ($frame as $index => $line) {
                $this->assertMatchesRegularExpression('/^[\x20-\x7e\x{0400}-\x{04ff}]*$/u', Cells::strip($line), "$locale, $screen, line $index");
            }
        }
    }

    /**
     * Get the languages.
     *
     * @return array<string, array{0: string}>
     */
    public static function locales(): array
    {
        return ['Ukrainian' => ['uk'], 'English' => ['en']];
    }

    /**
     * Test that the overview shows the years and quarters with their statuses in words, and the panel only where it
     * fits beside the table.
     *
     * @return void
     */
    public function testShowsTheOverviewWithItsPanelWhereItFits(): void
    {
        $wide = $this->text($this->app(120, 40)->frame());

        $this->assertStringContainsString('PryTax · ФОП 1 · ФОП 3 група', $wide[0]);
        $this->assertStringContainsString('дані на 05.12.2026 12:31', $wide[0]);
        $this->assertMatchesRegularExpression('/2026\s+6 500 000\.00/u', str_replace("\u{202F}", ' ', implode("\n", $wide)));
        $this->assertStringContainsString('› ', $wide[4]);
        $this->assertStringContainsString('IV кв.', $wide[4]);
        $this->assertStringContainsString('● триває', $wide[4]);
        $this->assertStringContainsString('● борг з 19.11.2026', implode("\n", $wide));
        $this->assertStringContainsString('● прострочено з 19.11.2026', implode("\n", $this->text($this->app(200, 50)->frame())));
        $this->assertStringContainsString('│ IV кв. 2026', $wide[2]);
        $this->assertStringContainsString('Дохід за кварталами', implode("\n", $wide));
        $this->assertStringContainsString('лишилось 1 591 049.00', str_replace("\u{202F}", ' ', implode("\n", $wide)));

        $narrow = $this->text($this->app(80, 24)->frame());

        $this->assertStringNotContainsString('Дохід за кварталами', implode("\n", $narrow));
        $this->assertStringNotContainsString('ЄСВ', $narrow[2]);
        $this->assertStringContainsString('● прострочено з 19.11.2026', implode("\n", $narrow));
        $this->assertStringNotContainsString(' c графік', $narrow[23]);
    }

    /**
     * Test that at the smallest size the overview gives up ЄСВ, then ВЗ, rather than cut the status, and the header
     * gives up when the data was loaded rather than cut the title.
     *
     * @param string $locale
     * @param list<string> $kept
     * @param list<string> $dropped
     *
     * @return void
     */
    #[DataProvider('narrowest')]
    public function testGivesUpColumnsBeforeTheStatusAtTheSmallest(string $locale, array $kept, array $dropped): void
    {
        App::setLocale($locale);
        $app = $this->app(60, 15);
        $app->overview['profile']['short_name'] = 'Коваленко О. П.';
        $frame = $this->text($app->frame());
        $lines = implode("\n", $frame);

        $this->assertSame('PryTax · Коваленко О. П. · ' . trans('terminal.group', ['group' => 3]), trim($frame[0]));

        foreach ($kept as $text) {
            $this->assertStringContainsString($text, $lines);
        }

        foreach ($dropped as $text) {
            $this->assertStringNotContainsString($text, $lines);
        }

        $this->assertStringNotContainsString('…', $lines);
    }

    /**
     * Get the languages, with what the smallest overview keeps and gives up.
     *
     * @return array<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public static function narrowest(): array
    {
        return [
            'Ukrainian' => ['uk', ['Період', 'Дохід, грн', 'ЄП', 'Статус', '● триває', '● борг з 19.11.2026', '● до 19.12.2026', 'ліміт 84.2 %'], ['ВЗ', 'ЄСВ', 'дані на']],
            'English' => ['en', ['Period', 'Income, UAH', 'ЄП', 'Status', '● in progress', '● overdue 2026-11-19', '● due 2026-12-19', 'cap 84.2%'], ['ВЗ', 'ЄСВ', 'as of']],
        ];
    }

    /**
     * Test that the table scrolls to keep the cursor in view, with its year's row when it is the year's first quarter.
     *
     * @return void
     */
    public function testScrollsTheTableToTheCursor(): void
    {
        $app = $this->app(60, 15);
        $earlier = $app->overview['years'][1];
        $earlier['year'] = 2024;
        $earlier['quarters'] = array_map(fn (array $quarter) => [...$quarter, 'year' => 2024], $earlier['quarters']);
        $app->overview['years'][] = $earlier;
        $app->cursor = 11;
        $lines = $this->text($app->frame());

        $this->assertStringContainsString('Період', $lines[2]);
        $this->assertStringContainsString('›   I кв.', $lines[13]);
        $this->assertStringNotContainsString('2026', $lines[3]);

        $app->cursor = 0;
        $lines = $this->text($app->frame());

        $this->assertStringContainsString('2026', $lines[3]);
        $this->assertStringContainsString('›   IV кв.', $lines[4]);

        // Down to 2024's first quarter: the view moves as little as it can, which shows the year's row above it
        $app->cursor = 8;
        $lines = $this->text($app->frame());

        $this->assertStringContainsString('2024', $lines[12]);
        $this->assertStringContainsString('›   IV кв.', $lines[13]);
    }

    /**
     * Test that the panel compares a whole quarter with a year earlier and the quarter before, but not one in progress.
     *
     * @return void
     */
    public function testComparesTheSelectionOnlyWithWholeSpans(): void
    {
        $app = $this->app(120, 40);
        $panel = implode("\n", $this->text($app->frame()));

        $this->assertStringNotContainsString('до того ж періоду торік', $panel);

        $app->cursor = 1;
        $app->size = [200, 50];
        $panel = str_replace("\u{202F}", ' ', implode("\n", $this->text($app->frame())));

        // III кв. 2026: 1 750 000 against 700 000 a year earlier, and 1 500 000 the quarter before
        $this->assertMatchesRegularExpression('/до того ж періоду торік[\s│]+\+150\.0 % · \+1 050 000\.00/u', $panel);
        $this->assertMatchesRegularExpression('/до попереднього періоду[\s│]+\+16\.7 % · \+250 000\.00/u', $panel);

        $app->cursor = 7;
        $panel = implode("\n", $this->text($app->frame()));

        $this->assertStringNotContainsString('до того ж періоду торік', $panel);
        $this->assertStringNotContainsString('до попереднього періоду', $panel);
    }

    /**
     * Test that the comparisons say plainly what they compare, and in the narrowest panel each fits on its line, with
     * the percent alone where the amount doesn't fit beside it.
     *
     * @param string $locale
     * @param string $yearAgo
     * @param string $before
     *
     * @return void
     */
    #[DataProvider('comparisons')]
    public function testFitsTheComparisonsInTheNarrowestPanel(string $locale, string $yearAgo, string $before): void
    {
        App::setLocale($locale);
        $app = $this->app(120, 40);
        $app->cursor = 1;
        $frame = $this->text($app->frame());
        $panel = implode("\n", array_map(fn (string $line) => preg_replace('/^.*│ /u', '', $line), $frame));

        $this->assertSame(OverviewScreen::PANEL_WIDTH[0], max(array_map(fn (string $line) => mb_strwidth(preg_replace('/^.*│ /u', '', $line)), array_slice($frame, 2, 30))));

        $this->assertMatchesRegularExpression('/' . preg_quote($yearAgo, '/') . ' +\+150\.0 ?%$/mu', $panel);
        $this->assertMatchesRegularExpression('/' . preg_quote($before, '/') . ' +\+16\.7 ?%$/mu', $panel);
        $this->assertStringNotContainsString('…', $panel);
    }

    /**
     * Get the languages with their comparisons' labels.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function comparisons(): array
    {
        return [
            'Ukrainian' => ['uk', 'до того ж періоду торік', 'до попереднього періоду'],
            'English' => ['en', 'vs a year earlier', 'vs previous period'],
        ];
    }

    /**
     * Test that the panel fits its height on purpose at every height: the chart gets lower first, then what was
     * received and the cap are left out, and the deadlines are never cut without a line saying how many more there
     * are, for one quarter (three deadlines) and a range of three (ten, of which four are listed).
     *
     * @param string $locale
     * @param string $received
     * @param string $more
     *
     * @return void
     */
    #[DataProvider('panelLanguages')]
    public function testFitsThePanelToItsHeight(string $locale, string $received, string $more): void
    {
        App::setLocale($locale);

        foreach ([[null, 3], [2, 10]] as [$anchor, $deadlines]) {
            foreach (range(15, 40) as $rows) {
                $app = $this->app(120, $rows);
                $app->anchor = $anchor;
                $frame = $this->text($app->frame());
                $panel = array_map(fn (string $line) => preg_replace('/^.*│ ?/u', '', $line), array_slice($frame, 2, $rows - 3));
                $listed = count(preg_grep('/^(\d{2}\.\d{2}\.\d{4}|\d{4}-\d{2}-\d{2}) /u', $panel));
                $left = preg_grep('/^' . preg_quote($more, '/') . '$/u', array_map(fn (string $line) => preg_replace('/\d+/', 'N', $line), $panel));
                $count = $left === [] ? 0 : (int) preg_replace('/\D/', '', $panel[array_key_first($left)]);
                $context = "$locale, " . ($anchor === null ? 'one quarter' : 'a range') . ", 120×$rows";

                $this->assertCount($rows, $frame, $context);
                $this->assertGreaterThan(0, $listed, $context);
                $this->assertSame($deadlines, $listed + $count, $context);

                if ($rows >= ($anchor === null ? 30 : 34)) {
                    $this->assertContains($received, $panel, $context);
                }

                if ($rows <= 24) {
                    $this->assertNotContains($received, $panel, $context);
                }
            }
        }

    }

    /**
     * Get the languages with the panel's label of what was received and the line of the deadlines left out.
     *
     * @return array<string, array{0: string, 1: string, 2: string}>
     */
    public static function panelLanguages(): array
    {
        return [
            'Ukrainian' => ['uk', 'Отримано', 'і ще N'],
            'English' => ['en', 'Received', 'and N more'],
        ];
    }

    /**
     * Test that the quarter shows its declaration, its deadlines and the receipts in view, which say where they are.
     *
     * @return void
     */
    public function testShowsTheQuarterWithItsReceiptsInView(): void
    {
        $app = $this->app(80, 24);
        $app->quarters = ['2026-3' => $this->quarterFixture(2026, 3, 30)];
        $app->opened = [[2026, 3]];
        $app->screen = TerminalApp::Quarter;
        $lines = str_replace("\u{202F}", ' ', implode("\n", $this->text($app->frame())));

        $this->assertStringContainsString('III кв. 2026 · ● прострочено з 19.11.2026 · до сплати 65 707.02', $lines);
        $this->assertStringContainsString('Декларація за III кв. 2026 · не подана', $lines);
        $this->assertMatchesRegularExpression('/Дохід\s+3 000 000\.00\s+2 000 000\.00\s+1 000 000\.00/u', $lines);
        $this->assertStringContainsString('Строки: декларація до 09.11.2026', $lines);
        $this->assertMatchesRegularExpression('/Надходження 1–\d+ \/ 30/u', $lines);
        $this->assertStringContainsString('Клієнт з дуже довгою назв', $lines);
        $this->assertStringContainsString('…', $lines);
    }

    /**
     * Test that at 60 columns the quarter cuts no number: the declaration takes its short headings (the last column
     * whole and in bold), the running text wraps, and the receipts give up the NBU rate.
     *
     * @param string $locale
     * @param list<string> $kept
     * @param list<string> $dropped
     *
     * @return void
     */
    #[DataProvider('narrowQuarters')]
    public function testFitsTheQuarterInSixtyColumns(string $locale, array $kept, array $dropped): void
    {
        App::setLocale($locale);
        $app = $this->app(60, 40);
        $app->quarters = ['2026-3' => $this->quarterFixture(2026, 3, 5)];
        $app->opened = [[2026, 3]];
        $app->screen = TerminalApp::Quarter;
        $frame = $app->frame();
        $lines = str_replace("\u{202F}", ' ', implode("\n", $this->text($frame)));

        foreach ($kept as $text) {
            $this->assertStringContainsString($text, $lines);
        }

        foreach ($dropped as $text) {
            $this->assertStringNotContainsString($text, $lines);
        }

        $this->assertMatchesRegularExpression('/\n {3}\S/u', $lines);
        $this->assertStringContainsString("\e[1m1\u{202F}000\u{202F}000.00\e[22m", implode("\n", $frame));
        $this->assertMatchesRegularExpression('/(02\.07\.2026|2026-07-02)\s+8 000\.00\s+USD\s+333 333\.33\s+Клієнт/u', $lines);
    }

    /**
     * Get the languages, with what a quarter at 60 columns shows and gives up.
     *
     * @return array<string, array{0: string, 1: list<string>, 2: list<string>}>
     */
    public static function narrowQuarters(): array
    {
        return [
            'Ukrainian' => ['uk', ['З поч. року', 'Попередньо', 'За квартал', 'Валюта', 'Від кого'], ['задекларовано', 'Курс НБУ', '41.6667']],
            'English' => ['en', ['Since 1 January', 'Previously declared', 'This quarter', 'Currency', 'From'], ['NBU rate', '41.6667']],
        ];
    }

    /**
     * Test that where the quarter's heading and its left-to-pay line wrap at a separator, the separator starts the next
     * line: none is lost at the break.
     *
     * @return void
     */
    public function testKeepsTheSeparatorWhereTheLeftToPayLineWraps(): void
    {
        $app = $this->app(60, 40);
        $app->quarters = ['2026-3' => $this->quarterFixture(2026, 3, 5)];
        $app->opened = [[2026, 3]];
        $app->screen = TerminalApp::Quarter;
        $lines = str_replace("\u{202F}", ' ', implode("\n", $this->text($app->frame())));

        $this->assertStringContainsString("III кв. 2026 · ● прострочено з 19.11.2026\n   · до сплати 65 707.02 · 01.07.2026 – 30.09.2026", $lines);
        $this->assertStringContainsString("Залишилось сплатити: 65 707.02 (ЄП 50 000.00\n   · ВЗ 10 000.00 · ЄСВ 5 707.02)", $lines);
    }

    /**
     * Test that where fewer than five receipts would fit under the declaration, the whole body scrolls as one, without
     * the blank lines between its blocks, and its last line says which receipts are in view and whether it goes on
     * below the window.
     *
     * @return void
     */
    public function testScrollsTheWholeQuarterWhenTheWindowIsShort(): void
    {
        $app = $this->app(60, 15);
        $app->quarters = ['2026-3' => $this->quarterFixture(2026, 3, 10)];
        $app->opened = [[2026, 3]];
        $app->screen = TerminalApp::Quarter;
        $frame = $this->text($app->frame());

        $this->assertStringContainsString('III кв. 2026', $frame[2]);
        $this->assertNotContains('', array_map(trim(...), array_slice($frame, 2, 12)));
        $this->assertSame('Далі нижче · надходжень: 10', trim($frame[13]));

        $app->handle(Key::END[0]);
        $frame = $this->text($app->frame());

        $this->assertSame('Надходження 1–10 / 10', trim($frame[13]));
        $this->assertStringContainsString('11.07.2026', $frame[12]);

        $app->handle(Key::UP);
        $app->handle(Key::UP);
        $this->assertSame('Надходження 1–8 / 10 · далі нижче', trim($this->text($app->frame())[13]));

        App::setLocale('en');
        $app->handle(Key::HOME[0]);
        $this->assertSame('More below · receipts: 10', trim($this->text($app->frame())[13]));

        // Where the declaration and five receipts fit, the layout keeps its blank lines
        App::setLocale('uk');
        $app->size = [80, 40];
        $frame = $this->text($app->frame());
        $this->assertContains(' Надходження', $frame);
        $this->assertContains('', array_map(trim(...), array_slice($frame, 2, 6)));
        $this->assertStringContainsString('11.07.2026', implode("\n", $frame));
    }

    /**
     * Test that a quarter without receipts, scrolled whole in a short window, says so once, and its last line says
     * the body goes on below until its end is in view.
     *
     * @return void
     */
    public function testSaysOnceThatAShortQuarterHasNoReceipts(): void
    {
        $app = $this->app(60, 15);
        $app->quarters = ['2026-3' => [...$this->quarterFixture(2026, 3), 'receipts' => []]];
        $app->opened = [[2026, 3]];
        $app->screen = TerminalApp::Quarter;
        $frame = $this->text($app->frame());

        $this->assertSame('Далі нижче', trim($frame[13]));
        $this->assertStringNotContainsString('Надходжень немає.', implode("\n", $frame));

        $app->handle(Key::END[0]);
        $frame = $this->text($app->frame());

        $this->assertSame(1, substr_count(implode("\n", $frame), 'Надходжень немає.'));
        $this->assertSame('Надходжень немає.', trim($frame[12]));
        $this->assertSame('', trim($frame[13]));
    }

    /**
     * Test that English keeps ФОП, ЄП, ВЗ and ЄСВ, and writes the quarters as Q1–Q4.
     *
     * @return void
     */
    public function testSpeaksEnglish(): void
    {
        App::setLocale('en');
        $lines = implode("\n", $this->text($this->app(120, 40)->frame()));

        $this->assertStringContainsString('ФОП, group 3', $lines);
        $this->assertStringContainsString('Income, UAH', $lines);
        $this->assertStringContainsString('ЄСВ', $lines);
        $this->assertStringContainsString('● overdue 2026-11-19', $lines);
        $this->assertStringContainsString('Q4 2026', $lines);
        $this->assertStringContainsString('q quit', $lines);
    }

    /**
     * Test that the help lists the keys as the app handles them, the picker's when there are several ФОП, and scrolls
     * where it is taller than the body.
     *
     * @return void
     */
    public function testListsEveryKeyInTheHelp(): void
    {
        $app = $this->app(120, 40);
        $app->screen = TerminalApp::Help;
        $top = $this->text($app->frame());
        $app->handle(Key::END[0]);
        $lines = implode("\n", [...$top, ...$this->text($app->frame())]);

        foreach (['↑/↓  k/j  PgUp/PgDn', 'Home/End  g/G', 'J/K  Shift+↑/↓', 'Enter  →  l', '↑/↓  k/j  PgUp/PgDn  Space', 'Esc  ←  h  Backspace', 'Вибір ФОП', '↑/↓  k/j  Home/End', 'q  Ctrl+C  Ctrl+D'] as $key) {
            $this->assertStringContainsString($key, $lines);
        }

        $this->assertMatchesRegularExpression('/Home\/End  g\/G\s+на початок \/ кінець надходжень/u', $lines);
        $this->assertMatchesRegularExpression('/z\s+заморозити чернетку: номер і PDF/u', $lines);
        $this->assertMatchesRegularExpression('/Backspace  Delete\s+видалити чернетку/u', $lines);
        $this->assertMatchesRegularExpression('/Enter  y\s+так, зробити/u', $lines);
        $this->assertMatchesRegularExpression('/Tab  Shift\+Tab\s+вибрати рядок податку/u', $lines);
        $this->assertMatchesRegularExpression('/P\s+усі несплачені рядки кварталу сплачено, після підсумку/u', $lines);
        $this->assertMatchesRegularExpression('/D\s+декларацію подано, з датою, лише клавішею y: квартал закривається, позначку не зняти/u', $lines);
        // Since the invoices' writes the help is taller than 120×40: it scrolls, and says so on its footer
        $this->assertStringContainsString('гортати', $top[39]);
        $app->handle(Key::HOME[0]);

        $app->size = [80, 15];
        $frame = $this->text($app->frame());
        $this->assertStringContainsString('Клавіші', $frame[2]);
        $this->assertStringContainsString('гортати', $frame[14]);

        $app->handle(Key::END[0]);
        $frame = $this->text($app->frame());
        $this->assertStringContainsString('Ctrl+D', $frame[13]);
        $this->assertSame(TerminalApp::Help, $app->screen);
    }

    /**
     * Test that at 60 columns the help wraps a description under its own column instead of cutting it, and still
     * scrolls to its end.
     *
     * @return void
     */
    public function testWrapsTheHelpUnderItsColumn(): void
    {
        App::setLocale('en');
        $app = $this->app(60, 15);
        $app->screen = TerminalApp::Help;
        $app->handle(Key::DOWN);
        $app->handle(Key::DOWN);
        $app->handle(Key::DOWN);
        $frame = $this->text($app->frame());
        $range = array_search(true, array_map(fn (string $line) => str_contains($line, 'J/K  Shift+↑/↓'), $frame), true);

        $this->assertIsInt($range);
        $this->assertMatchesRegularExpression('/J\/K  Shift\+↑\/↓\s+extend the selection to a$/u', $frame[$range]);
        $this->assertSame(mb_strpos($frame[$range], 'extend'), mb_strpos($frame[$range + 1], 'range'));
        $this->assertStringNotContainsString('…', implode("\n", $frame));

        $app->handle(Key::END[0]);
        $this->assertStringContainsString('Ctrl+D', implode("\n", $this->text($app->frame())));
    }

    /**
     * Test that under 60×15 one centred line asks for a larger window.
     *
     * @return void
     */
    public function testAsksForALargerWindowWhenTooSmall(): void
    {
        $frame = $this->text($this->app(50, 12)->frame());

        $this->assertCount(12, $frame);
        $this->assertSame(1, count(array_filter($frame, fn (string $line) => trim($line) !== '')));
        $this->assertStringContainsString('Збільште вікно: щонайменше 60×15, зараз 50×12.', $frame[5]);

        $frame = $this->text($this->app(30, 10)->frame());

        $this->assertSame(['Збільште вікно: щонайменше', '60×15, зараз 30×10.'], array_values(array_map('trim', array_filter($frame, fn (string $line) => trim($line) !== ''))));
    }

    /**
     * Test that the selection is visible without colour: reverse video and the cursor's marker; and a range's rows
     * are marked.
     *
     * @return void
     */
    public function testShowsTheSelectionWithoutColour(): void
    {
        $app = $this->app(80, 24, false, ['NO_COLOR' => '1']);
        $app->anchor = 2;
        $frame = $app->frame();

        $this->assertStringStartsWith(" \e[7m\e[1m›\e[22m", $frame[4]);
        $this->assertStringStartsWith(" \e[7m│", $frame[5]);
        $this->assertStringStartsWith(" \e[7m│", $frame[6]);
        $this->assertStringNotContainsString("\e[7m", $frame[7]);
        $this->assertDoesNotMatchRegularExpression('/\e\[(3|4|9)\d(;|m)|\e\[38;/', implode('', $frame));
    }

    /**
     * Test that the quarter's tax lines sit under the declaration with a cursor told apart without colour (its marker
     * and reverse video): the arrows still scroll the receipts, Tab and Shift+Tab move the cursor round, its window
     * keeps it in view; where the whole body scrolls as one, Tab scrolls it to the cursor and scrolling away takes
     * the cursor to a line in view.
     *
     * @return void
     */
    public function testMovesTheTaxLinesCursorAndKeepsItInView(): void
    {
        $app = $this->app(100, 40);
        $app->quarters = ['2026-3' => $this->quarterFixture(2026, 3, 12, true)];
        $app->opened = [[2026, 3]];
        $app->screen = TerminalApp::Quarter;
        $text = fn () => str_replace("\u{202F}", ' ', implode("\n", $this->text($app->frame())));

        $this->assertMatchesRegularExpression('/Податки( 1–\d+ \/ 11)?\n › ЄСВ\s+за серпень\s+1 902\.34\s+до 19\.10\.2026\s+не сплачено/u', $text());
        $cursor = array_values(array_filter($app->frame(), fn (string $line) => str_contains(Cells::strip($line), ' › ЄСВ')));
        $this->assertCount(1, $cursor);
        $this->assertStringContainsString("\e[7m", $cursor[0]);
        $this->assertDoesNotMatchRegularExpression('/\e\[(3|4|9)\d(;|m)|\e\[38;/', implode('', $app->frame()));

        // The arrows scroll the receipts, as before; the cursor stays
        $app->handle(Key::DOWN);
        $this->assertSame([1, 0], [$app->scroll, $app->taxLine]);

        // Tab round: back from the first to the last, which the window shows
        $app->handle(Key::SHIFT_TAB);
        $this->assertSame(10, $app->taxLine);
        $this->assertMatchesRegularExpression('/ › ЄП\s+за III кв\. 2026\s+5 000\.00\s+сплачено 19\.11\.2026/u', $text());
        $app->handle(Key::TAB);
        $this->assertSame(0, $app->taxLine);

        // A short window scrolls the whole body: Tab brings the cursor into view, scrolling takes it along
        $app->size = [60, 15];
        foreach (range(1, 9) as $step) {
            $app->handle(Key::TAB);
        }
        $this->assertMatchesRegularExpression('/ › ЄСВ\s+за липень/u', $text());
        $app->handle(Key::UP);
        $text();
        $this->assertLessThan(9, $app->taxLine);
        $this->assertStringContainsString(' › ', $text());
    }

    /**
     * Test that the panel's deadlines leave out a filed declaration's (as the app's alerts do), and keep its taxes'.
     *
     * @return void
     */
    public function testLeavesAFiledDeclarationsDeadlineOutOfThePanel(): void
    {
        $app = $this->app(120, 40);
        $app->cursor = 1;
        $panel = fn () => implode("\n", $this->text($app->frame()));

        $this->assertMatchesRegularExpression('/09\.12\.2026\s+декларація, III кв\./u', $panel());

        $app->overview['years'][0]['quarters'][1]['declaration'] = 'submitted';

        $this->assertStringNotContainsString('декларація, III кв.', $panel());
        $this->assertMatchesRegularExpression('/19\.12\.2026\s+ЄП і ВЗ, III кв\./u', $panel());
    }

    /**
     * Test that the chart draws its bars in eighths, the highest full, and marks the selected bars without colour.
     *
     * @return void
     */
    public function testDrawsTheChartInEighths(): void
    {
        $bars = [
            ['value' => '100.00', 'label' => '1', 'group' => '2026', 'selected' => false],
            ['value' => '50.00', 'label' => '2', 'group' => '2026', 'selected' => true],
            ['value' => '0.00', 'label' => '3', 'group' => '2026', 'selected' => false],
        ];

        $lines = array_map(Cells::strip(...), Chart::lines($bars, 20, 2, Style::plain()));

        $this->assertSame(['██', '██ ██', '   ▔▔', '1  2  3', '2026'], $lines);
        $this->assertSame(['##', '## ##', '   ^^', '1  2  3', '2026'], array_map(Cells::strip(...), Chart::lines($bars, 20, 2, Style::plain(true))));
    }

    /**
     * Get the app on the fixed overview, at the size.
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
        $output = new BufferedOutput(decorated: true);
        $source = $this->sourceFixture(3);
        $app = new TerminalApp($source, new Terminal, $output, 1, 'auto', $ascii, $env);
        $app->profiles = $source->profiles();
        $app->overview = $source->overview(1);
        $app->quarters = ['2026-4' => $this->quarterFixture(2026, 4)];
        $app->opened = [[2026, 4]];
        $app->size = [$cols, $rows];

        return $app;
    }

    /**
     * Get the frame's lines without escape codes.
     *
     * @param list<string> $frame
     *
     * @return list<string>
     */
    private function text(array $frame): array
    {
        return array_map(Cells::strip(...), $frame);
    }
}
