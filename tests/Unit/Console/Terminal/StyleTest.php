<?php

namespace Tests\Unit\Console\Terminal;

use PHPUnit\Framework\TestCase;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\Style;

/**
 * Class StyleTest.
 *
 * Running text wrapped by `Style::flow()`: at word boundaries, never before a number (an amount grouped by spaces, a
 * date after its preposition) nor at a no-break space, a ` · ` between parts left out where a line breaks, the
 * following lines indented, each part keeping its style.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Unit\Console\Terminal
 */
class StyleTest extends TestCase
{
    /**
     * Test that running text wraps at words, keeping a number with the word before it, and indents what follows.
     *
     * @return void
     */
    public function testWrapsAtWordsKeepingNumbersWithTheirWords(): void
    {
        $lines = Style::plain()->flow([['Строки: декларація до 09.11.2026, ЄП і ВЗ до 19.11.2026, ЄСВ до 19.10.2026']], 30);

        $this->assertSame(['Строки: декларація', '  до 09.11.2026, ЄП і ВЗ', '  до 19.11.2026, ЄСВ', '  до 19.10.2026'], $lines);
        $this->assertSame(['ЄСВ: 5 707.02 за квартал', 'з 17 121.06'], Style::plain()->flow([['ЄСВ: 5 707.02 за квартал з 17 121.06']], 26, 0));
        $this->assertSame(['Квартали II кв. 2026', '  – III кв. 2026'], Style::plain()->flow([["Квартали II\u{00A0}кв.\u{00A0}2026 – III\u{00A0}кв.\u{00A0}2026"]], 22));
    }

    /**
     * Test that a separator between parts starts the next line where the line breaks there (never lost), and stays
     * between them where they fit together; each part keeps its style.
     *
     * @return void
     */
    public function testStartsTheNextLineWithTheSeparatorWhereALineBreaks(): void
    {
        $style = Style::plain();
        $parts = [['III кв. 2026', 'bold'], [' · '], ['сплачено · до сплати 0.00'], [' · 01.07.2026', 'dim']];

        $this->assertSame(['III кв. 2026 · сплачено · до сплати 0.00 · 01.07.2026'], array_map(Cells::strip(...), $style->flow($parts, 60)));
        $this->assertSame(['III кв. 2026 · сплачено', '  · до сплати 0.00 · 01.07.2026'], array_map(Cells::strip(...), $style->flow($parts, 32)));

        $lines = $style->flow($parts, 32);

        $this->assertStringStartsWith("\e[1mIII кв.", $lines[0]);
        $this->assertStringEndsWith(" \e[2m· 01.07.2026\e[22m", $lines[1]);
    }

    /**
     * Test that a word wider than a line (a file's path) is broken across lines after its `/`, where it has one, else
     * where the line ends; beside the words before it, and never cut.
     *
     * @return void
     */
    public function testBreaksAWordWiderThanALineAtItsSlashes(): void
    {
        $path = '/home/olena/Documents/Invoices/2026/Kovalenko_Olena_Invoice_2026_11_BL-2026-11-30-14.pdf';
        $lines = Style::plain()->flow([["Збережено: $path"]], 30, 0);

        $this->assertSame(['Збережено: /home/olena/', 'Documents/Invoices/2026/', 'Kovalenko_Olena_Invoice_2026_1', '1_BL-2026-11-30-14.pdf'], $lines);
        $this->assertSame("Збережено: $path", $lines[0] . implode('', array_slice($lines, 1)));
        $this->assertLessThanOrEqual(30, max(array_map(Cells::width(...), $lines)));
    }
}
