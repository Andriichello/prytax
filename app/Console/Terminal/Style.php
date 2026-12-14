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
     * Wrap running text, made of parts each in its own style, into lines of at most the width at word boundaries,
     * the following lines indented. It never breaks before a number (an amount grouped by spaces and `до 09.11.2026`
     * stay whole), after a dash (`– III кв.`) or at a no-break space (U+00A0, written as a space); it breaks first at a
     * ` · ` (where what follows, up to the next one, doesn't fit beside it), which then starts the next line, as a dash
     * does, so no separator is lost. A word wider than a line
     * (a file's path) is broken across lines, after a `/` where it has one, else where the line ends: never cut.
     *
     * @param list<array{0: string, 1?: string|null}> $parts Each text and its style: `bold`, `dim`, a colour's role or null.
     * @param int $width
     * @param int $indent The spaces before each following line.
     *
     * @return list<string>
     */
    public function flow(array $parts, int $width, int $indent = 2): array
    {
        /** @var list<array{pieces: list<array{0: string, 1: string|null}>, cells: int, separator: bool}> $units */
        $units = [];

        $glued = false;

        foreach ($parts as $part) {
            $words = preg_split('/(?<![–—]) (?![\d ])|(?<=[·|]) /u', $part[0]) ?: [];

            foreach ($words as $index => $word) {
                if ($word === '') {
                    continue;
                }

                $piece = [str_replace("\u{00A0}", ' ', $word), $part[1] ?? null];
                $isSeparator = in_array($word, ['·', '|'], true);

                if ($index === 0 && $glued && !$isSeparator) {
                    $last = array_key_last($units);
                    $units[$last]['pieces'][] = $piece;
                    $units[$last]['cells'] += Cells::width($word);
                } else {
                    $units[] = ['pieces' => [$piece], 'cells' => Cells::width($word), 'separator' => $isSeparator];
                }
            }

            $last = $words === [] ? '' : $words[array_key_last($words)];
            $glued = $last !== '' && !in_array($last, ['·', '|'], true);
        }

        $lines = [];
        $current = [];
        $used = 0;

        foreach ($units as $index => $unit) {
            $room = $lines === [] ? $width : $width - $indent;

            // A word wider than a line of its own: broken, beside what is on the line where enough room is left
            if (!$unit['separator'] && count($unit['pieces']) === 1 && $unit['cells'] > max(1, $width - $indent)) {
                [$rest, $role] = $unit['pieces'][0];

                while ($rest !== '') {
                    $room = $lines === [] ? $width : $width - $indent;
                    $free = $current === [] ? $room : $room - $used - 1;

                    if (Cells::width($rest) <= $free) {
                        $used += ($current === [] ? 0 : 1) + Cells::width($rest);
                        $current[] = ['pieces' => [[$rest, $role]], 'cells' => Cells::width($rest), 'separator' => false];

                        break;
                    }

                    if ($free < min(12, $room) && $current !== []) {
                        $lines[] = $this->joined($current, $lines === [] ? 0 : $indent);
                        [$current, $used] = [[], 0];

                        continue;
                    }

                    $head = self::headOf($rest, max(1, $free));
                    $current[] = ['pieces' => [[$head, $role]], 'cells' => Cells::width($head), 'separator' => false];
                    $lines[] = $this->joined($current, $lines === [] ? 0 : $indent);
                    [$current, $used] = [[], 0];
                    $rest = mb_substr($rest, mb_strlen($head));
                }

                continue;
            }

            if ($unit['separator']) {
                $segment = [];

                foreach (array_slice($units, $index + 1) as $following) {
                    if ($following['separator']) {
                        break;
                    }

                    $segment[] = $following['cells'];
                }

                if ($current === [] || $segment === []) {
                    continue;
                }

                // The separator and what follows it, up to the next one, go on the next line where they don't fit beside
                if ($used + 1 + $unit['cells'] + 1 + array_sum($segment) + count($segment) - 1 > $room) {
                    $lines[] = $this->joined($current, $lines === [] ? 0 : $indent);
                    [$current, $used] = [[], 0];
                }
            } elseif ($current !== [] && $used + 1 + $unit['cells'] > $room) {
                $lines[] = $this->joined($current, $lines === [] ? 0 : $indent);
                [$current, $used] = [[], 0];
            }

            $used += ($current === [] ? 0 : 1) + $unit['cells'];
            $current[] = $unit;
        }

        if ($current !== [] || $lines === []) {
            $lines[] = $this->joined($current, $lines === [] ? 0 : $indent);
        }

        return $lines;
    }

    /**
     * Get the head of a word that fits the width: up to its last `/` within it, where there is one; else as much as
     * fits.
     *
     * @param string $word Plain text, wider than the width.
     * @param int $width
     *
     * @return string
     */
    protected static function headOf(string $word, int $width): string
    {
        $head = '';
        $slash = '';

        foreach (mb_str_split($word) as $character) {
            if (Cells::width($head . $character) > $width) {
                break;
            }

            $head .= $character;

            if ($character === '/' && mb_strlen($head) < mb_strlen($word)) {
                $slash = $head;
            }
        }

        return $slash !== '' ? $slash : ($head === '' ? mb_substr($word, 0, 1) : $head);
    }

    /**
     * Join the units of a line by spaces, each piece in its style, after the indent.
     *
     * @param list<array{pieces: list<array{0: string, 1: string|null}>, cells: int, separator: bool}> $units
     * @param int $indent
     *
     * @return string
     */
    protected function joined(array $units, int $indent): string
    {
        $pieces = [];
        $append = function (string $text, ?string $role) use (&$pieces): void {
            $last = array_key_last($pieces);

            if ($last !== null && $pieces[$last][1] === $role) {
                $pieces[$last][0] .= $text;
            } else {
                $pieces[] = [$text, $role];
            }
        };

        foreach ($units as $unit) {
            foreach ($unit['pieces'] as $index => [$text, $role]) {
                // The space between words of the same style is in it, so a style's run is written at once
                if ($index === 0 && $pieces !== []) {
                    $append(' ', $pieces[array_key_last($pieces)][1] === $role ? $role : null);
                }

                $append($text, $role);
            }
        }

        return str_repeat(' ', $indent) . implode('', array_map(fn (array $piece) => $this->styled($piece[0], $piece[1]), $pieces));
    }

    /**
     * Write the text in a style: `bold`, `dim`, a colour's role, or none.
     *
     * @param string $text
     * @param string|null $role
     *
     * @return string
     */
    protected function styled(string $text, ?string $role): string
    {
        return match ($role) {
            null => $text,
            'bold' => $this->bold($text),
            'dim' => $this->dim($text),
            default => $this->color($text, $role),
        };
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
