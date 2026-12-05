<?php

namespace Tests\Unit\Console\Terminal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PryTax\Console\Terminal\Cells;
use PryTax\Console\Terminal\Keys;

/**
 * Class CellsTest.
 *
 * Text in the terminal's cells: Cyrillic, `—` and the money format's narrow no-break space count one cell each and
 * escape codes none; padding and truncating go by cells, keep the escape codes and end a cut with the ellipsis; and
 * what the terminal sends at once splits into its keys, dropping its answers to queries.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Unit\Console\Terminal
 */
class CellsTest extends TestCase
{
    /**
     * Test that the width counts cells, not bytes, and no escape codes.
     *
     * @param string $text
     * @param int $width
     *
     * @return void
     */
    #[DataProvider('widths')]
    public function testCountsTheCellsOfText(string $text, int $width): void
    {
        $this->assertSame($width, Cells::width($text));
    }

    /**
     * Get texts and their widths.
     *
     * @return array<string, array{0: string, 1: int}>
     */
    public static function widths(): array
    {
        return [
            'Cyrillic' => ['Дохід, грн', 10],
            'an amount grouped by U+202F' => ["1\u{202F}861\u{202F}142.55", 12],
            'a dash and glyphs' => ['— › ● ▆ │ …', 11],
            'colour codes' => ["\e[38;2;84;138;247m●\e[39m сплачено", 10],
        ];
    }

    /**
     * Test that a cut ends with the ellipsis within the width, keeps the escape codes and resets them.
     *
     * @return void
     */
    public function testTruncatesByCellsKeepingEscapeCodes(): void
    {
        $this->assertSame("1\u{202F}861…", Cells::truncate("1\u{202F}861\u{202F}142.55", 6));
        $this->assertSame('Коваленко', Cells::truncate('Коваленко', 9));
        $this->assertSame('Кова...', Cells::truncate('Коваленко', 7, '...'));

        $cut = Cells::truncate("\e[1mЛіміт доходу\e[22m", 6);

        $this->assertSame(6, Cells::width($cut));
        $this->assertSame("\e[1mЛіміт…\e[0m", $cut);
    }

    /**
     * Test that padding fills the width on either side, and a line spread puts its parts on both ends.
     *
     * @return void
     */
    public function testPadsAndSpreadsByCells(): void
    {
        $this->assertSame('ЄП   ', Cells::pad('ЄП', 5));
        $this->assertSame("  1\u{202F}000.00", Cells::pad("1\u{202F}000.00", 10, true));
        $this->assertSame('Дохід     12.00', Cells::spread('Дохід', '12.00', 15));
        $this->assertSame(15, Cells::width(Cells::spread('Дуже довгий підпис зліва', '12.00', 15)));
        $this->assertSame('  ЄСВ', Cells::center('ЄСВ', 8));
    }

    /**
     * Test that what is read at once splits into keys, and a terminal's answers are dropped.
     *
     * @return void
     */
    public function testSplitsInputIntoKeys(): void
    {
        $this->assertSame(
            ['j', 'j', "\e[B", "\e[1;2A", "\eOA", 'Я', "\e"],
            Keys::split("jj\e[B\e[1;2A\eOA\e]11;rgb:1919/1a1a/1c1c\e\\Я\e[?62;22c\e"),
        );
        $this->assertSame(["\e[5~", "\x03"], Keys::split("\e[5~\x03"));
    }
}
