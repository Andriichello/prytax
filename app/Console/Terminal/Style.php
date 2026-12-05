<?php

namespace PryTax\Console\Terminal;

/**
 * Class Style.
 *
 * How the screens style their text: the theme's colours and the glyphs, bold and dim (attributes, which stay readable
 * on any background, and are drawn without colour too), a status's dot in its colour, and a selected row on the
 * selection's background (reverse video without colour). Each style ends with its own reset (`39`, `22`, `49`, `27`),
 * never a full one, so styles inside a selected row keep its background.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class Style
{
    /**
     * The colour of each status's dot.
     *
     * @var array<string, string>
     */
    public const array STATUS_ROLES = [
        QuarterStatus::Paid => 'success',
        QuarterStatus::Due => 'warning',
        QuarterStatus::Overdue => 'danger',
        QuarterStatus::InProgress => 'accent',
    ];

    /**
     * Style constructor.
     *
     * @param Theme $theme
     * @param Glyphs $glyphs
     */
    public function __construct(public readonly Theme $theme, public readonly Glyphs $glyphs) {}

    /**
     * Get a style without colour, in Unicode or ASCII, such as the tests' and piped output's.
     *
     * @param bool $ascii
     *
     * @return self
     */
    public static function plain(bool $ascii = false): self
    {
        return new self(new Theme(Theme::NoColor), Glyphs::of($ascii));
    }

    /**
     * Write the text in bold.
     *
     * @param string $text
     *
     * @return string
     */
    public function bold(string $text): string
    {
        return $text === '' ? '' : "\e[1m$text\e[22m";
    }

    /**
     * Write the text dim, as secondary text.
     *
     * @param string $text
     *
     * @return string
     */
    public function dim(string $text): string
    {
        return $text === '' ? '' : "\e[2m$text\e[22m";
    }

    /**
     * Write the text in a role's colour.
     *
     * @param string $text
     * @param string $role
     *
     * @return string
     */
    public function color(string $text, string $role): string
    {
        return $this->theme->color($text, $role);
    }

    /**
     * Write the text in the accent, in bold.
     *
     * @param string $text
     *
     * @return string
     */
    public function accent(string $text): string
    {
        return $this->bold($this->color($text, 'accent'));
    }

    /**
     * Get a status's dot in its colour, or a space where nothing was owed.
     *
     * @param string $status
     *
     * @return string
     */
    public function dot(string $status): string
    {
        $role = self::STATUS_ROLES[$status] ?? null;

        return $role === null ? ' ' : $this->color($this->glyphs->dot, $role);
    }

    /**
     * Write a line (padded to its width) on the selection's background.
     *
     * @param string $line
     *
     * @return string
     */
    public function selected(string $line): string
    {
        return $this->theme->selectionStart() . $line . $this->theme->selectionEnd();
    }

    /**
     * Cut or pad the text to the width, with the glyphs' ellipsis.
     *
     * @param string $text
     * @param int $width
     * @param bool $alignRight
     *
     * @return string
     */
    public function pad(string $text, int $width, bool $alignRight = false): string
    {
        return Cells::pad($text, $width, $alignRight, $this->glyphs->ellipsis);
    }

    /**
     * Cut the text to the width, with the glyphs' ellipsis.
     *
     * @param string $text
     * @param int $width
     *
     * @return string
     */
    public function truncate(string $text, int $width): string
    {
        return Cells::truncate($text, $width, $this->glyphs->ellipsis);
    }

    /**
     * Get a horizontal rule of the width.
     *
     * @param int $width
     *
     * @return string
     */
    public function rule(int $width): string
    {
        return $this->dim(str_repeat($this->glyphs->rule, max(0, $width)));
    }
}
