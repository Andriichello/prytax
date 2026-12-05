<?php

namespace Tests\Unit\Console\Terminal;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PryTax\Console\Terminal\AppTerminal;
use PryTax\Console\Terminal\Glyphs;
use PryTax\Console\Terminal\Theme;

/**
 * Class ThemeTest.
 *
 * The full-screen app's colour depth (none, 16, 256, 24-bit) by the environment, its scheme by `--theme`,
 * `PRYTAX_TERMINAL_THEME`, the terminal's background or `COLORFGBG`, the same colours at every depth, and ASCII by
 * `--ascii` or `PRYTAX_TERMINAL_ASCII`.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Unit\Console\Terminal
 */
class ThemeTest extends TestCase
{
    /**
     * Test that the colour depth follows the environment.
     *
     * @param array<string, string> $env
     * @param bool $decorated
     * @param string $depth
     *
     * @return void
     */
    #[DataProvider('depths')]
    public function testChoosesTheColourDepth(array $env, bool $decorated, string $depth): void
    {
        $this->assertSame($depth, Theme::depthFor($env, $decorated));
    }

    /**
     * Get environments and their depths.
     *
     * @return array<string, array{0: array<string, string>, 1: bool, 2: string}>
     */
    public static function depths(): array
    {
        return [
            'NO_COLOR' => [['NO_COLOR' => '1', 'COLORTERM' => 'truecolor', 'TERM' => 'xterm-256color'], true, Theme::NoColor],
            'an empty NO_COLOR' => [['NO_COLOR' => '', 'TERM' => 'xterm-256color'], true, Theme::Ansi256],
            'output not decorated' => [['COLORTERM' => 'truecolor'], false, Theme::NoColor],
            'a dumb terminal' => [['TERM' => 'dumb', 'COLORTERM' => 'truecolor'], true, Theme::NoColor],
            'COLORTERM=truecolor' => [['TERM' => 'xterm', 'COLORTERM' => 'truecolor'], true, Theme::TrueColor],
            'COLORTERM=24bit' => [['COLORTERM' => '24bit'], true, Theme::TrueColor],
            '256 colours' => [['TERM' => 'screen-256color'], true, Theme::Ansi256],
            'the 16' => [['TERM' => 'xterm'], true, Theme::Ansi16],
        ];
    }

    /**
     * Test that the scheme is the one asked for, else the background's, else COLORFGBG's, else dark.
     *
     * @return void
     */
    public function testChoosesTheScheme(): void
    {
        $this->assertSame('light', Theme::schemeFor('light', ['PRYTAX_TERMINAL_THEME' => 'dark'], [0, 0, 0]));
        $this->assertSame('dark', Theme::schemeFor('auto', ['PRYTAX_TERMINAL_THEME' => 'dark'], [255, 255, 255]));
        $this->assertSame('light', Theme::schemeFor('auto', [], [244, 243, 238]));
        $this->assertSame('dark', Theme::schemeFor('auto', ['COLORFGBG' => '0;15'], [25, 26, 28]));
        $this->assertSame('light', Theme::schemeFor('auto', ['COLORFGBG' => '0;15'], null));
        $this->assertSame('dark', Theme::schemeFor('auto', ['COLORFGBG' => '15;0'], null));
        $this->assertSame('dark', Theme::schemeFor('auto', [], null));
    }

    /**
     * Test that a role has its colour at every depth, the nearest at 256 and 16, and none without colour; the
     * selection is reverse video without colour and at 16.
     *
     * @return void
     */
    public function testWritesTheSameColoursAtEveryDepth(): void
    {
        $this->assertSame("\e[38;2;84;138;247m●\e[39m", (new Theme(Theme::TrueColor, 'dark'))->color('●', 'accent'));
        $this->assertSame('38;5;69', (new Theme(Theme::Ansi256, 'dark'))->code('accent', false));
        $this->assertSame('94', (new Theme(Theme::Ansi16, 'dark'))->code('accent', false));
        $this->assertSame('32', (new Theme(Theme::Ansi16, 'light'))->code('success', false));
        $this->assertSame('31', (new Theme(Theme::Ansi16, 'light'))->code('danger', false));
        $this->assertSame('33', (new Theme(Theme::Ansi16, 'light'))->code('warning', false));
        $this->assertSame('●', (new Theme(Theme::NoColor, 'dark'))->color('●', 'accent'));
        $this->assertSame("\e[7m", (new Theme(Theme::NoColor))->selectionStart());
        $this->assertSame("\e[7m", (new Theme(Theme::Ansi16))->selectionStart());
        $this->assertSame("\e[48;2;233;237;251m", (new Theme(Theme::TrueColor, 'light'))->selectionStart());
    }

    /**
     * Test that the terminal's answer about its background is read, and anything else isn't a colour.
     *
     * @return void
     */
    public function testReadsTheBackgroundsAnswer(): void
    {
        $this->assertSame([25, 26, 28], AppTerminal::colorOf("\e]11;rgb:1919/1a1a/1c1c\e\\\e[?62;22c"));
        $this->assertSame([255, 0, 136], AppTerminal::colorOf("\e]11;rgb:ff/00/88\a"));
        $this->assertNull(AppTerminal::colorOf("\e[?62;22c"));
        $this->assertNull(AppTerminal::colorOf(''));
    }

    /**
     * Test that ASCII is drawn with `--ascii` or `PRYTAX_TERMINAL_ASCII`, without a glyph beyond ASCII.
     *
     * @return void
     */
    public function testDrawsAsciiWhenAsked(): void
    {
        $this->assertTrue(Glyphs::asciiFor(true, []));
        $this->assertTrue(Glyphs::asciiFor(false, ['PRYTAX_TERMINAL_ASCII' => '1']));
        $this->assertFalse(Glyphs::asciiFor(false, ['PRYTAX_TERMINAL_ASCII' => '0']));
        $this->assertFalse(Glyphs::asciiFor(false, []));

        $glyphs = Glyphs::of(true);
        $all = implode('', [$glyphs->cursor, $glyphs->range, $glyphs->dot, $glyphs->ellipsis, $glyphs->rule, $glyphs->separator, ...$glyphs->eighths, $glyphs->filled, $glyphs->empty, $glyphs->mark]);

        $this->assertMatchesRegularExpression('/^[\x20-\x7e]+$/', $all);
    }
}
