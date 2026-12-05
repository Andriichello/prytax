<?php

namespace PryTax\Console\Terminal;

/**
 * Class Theme.
 *
 * The full-screen app's colours: the app's own tokens (`resources/css/app.css` for light, `theme-dark.css` for dark:
 * accent, positive, warning, negative, the accent's soft shade for the selection) at the terminal's colour depth,
 * with the nearest colours at 256 and 16. Text keeps **the terminal's own foreground** (never a colour of the theme,
 * which would vanish on the other background); secondary text is dim; colour is only for the accent, the selection
 * and the statuses. Without colour (`NO_COLOR`, output not decorated, `TERM=dumb`) it writes no colour at all, and
 * the selection is drawn in reverse video.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class Theme
{
    /**
     * No colour at all.
     *
     * @var string
     */
    public const string NoColor = 'none';

    /**
     * The 16 ANSI colours.
     *
     * @var string
     */
    public const string Ansi16 = '16';

    /**
     * The 256 colours of xterm.
     *
     * @var string
     */
    public const string Ansi256 = '256';

    /**
     * 24-bit colour.
     *
     * @var string
     */
    public const string TrueColor = '24bit';

    /**
     * The colours of each scheme, by role, from the app's tokens.
     *
     * @var array<string, array<string, string>>
     */
    public const array PALETTES = [
        'light' => [
            'accent' => '#2b45b8',
            'success' => '#17683f',
            'warning' => '#8a4b00',
            'danger' => '#a61b1b',
            'selection' => '#e9edfb',
        ],
        'dark' => [
            'accent' => '#548af7',
            'success' => '#6aab73',
            'warning' => '#d6ae58',
            'danger' => '#f87a82',
            'selection' => '#25324d',
        ],
    ];

    /**
     * The hues of the 16's chromatic colours, by their SGR foreground code (the normal ones; the bright ones are 60
     * more): the colour of the nearest hue stands for a colour at 16.
     *
     * @var array<int, int>
     */
    protected const array HUES = [31 => 0, 33 => 60, 32 => 120, 36 => 180, 34 => 240, 35 => 300];

    /**
     * Theme constructor.
     *
     * @param string $depth The colour depth: `none`, `16`, `256` or `24bit`.
     * @param string $scheme `light` or `dark`.
     */
    public function __construct(public readonly string $depth, public readonly string $scheme = 'dark') {}

    /**
     * Get the colour depth of the terminal: none when `NO_COLOR` is set, the output isn't decorated or `TERM` is
     * `dumb`; 24-bit when `COLORTERM` is `truecolor` or `24bit`; 256 when `TERM` has `256color`; else the 16.
     *
     * @param array<string, string|false> $env
     * @param bool $decorated
     *
     * @return string
     */
    public static function depthFor(array $env, bool $decorated): string
    {
        $term = strtolower((string) ($env['TERM'] ?? ''));
        $colorTerm = strtolower((string) ($env['COLORTERM'] ?? ''));

        return match (true) {
            (string) ($env['NO_COLOR'] ?? '') !== '', !$decorated, $term === 'dumb' => self::NoColor,
            in_array($colorTerm, ['truecolor', '24bit'], true) => self::TrueColor,
            str_contains($term, '256color') => self::Ansi256,
            default => self::Ansi16,
        };
    }

    /**
     * Get the scheme: the one asked for (`--theme=light|dark`, or `PRYTAX_TERMINAL_THEME` when the option is
     * `auto`); else by the terminal's background, when it told it; else by `COLORFGBG`; else dark.
     *
     * @param string $option
     * @param array<string, string|false> $env
     * @param array{0: int, 1: int, 2: int}|null $background The terminal's background, as it answered, or null.
     *
     * @return string
     */
    public static function schemeFor(string $option, array $env, ?array $background): string
    {
        $asked = strtolower(trim($option)) === 'auto' ? strtolower(trim((string) ($env['PRYTAX_TERMINAL_THEME'] ?? ''))) : strtolower(trim($option));

        if (in_array($asked, ['light', 'dark'], true)) {
            return $asked;
        }

        if ($background !== null) {
            return self::luminance($background) > 0.5 ? 'light' : 'dark';
        }

        // `15;0`: the foreground's colour, then the background's, of the 16; 7 and 9–15 are light ones
        $colors = explode(';', (string) ($env['COLORFGBG'] ?? ''));
        $last = end($colors);

        if (ctype_digit($last)) {
            return in_array((int) $last, [7, 9, 10, 11, 12, 13, 14, 15], true) ? 'light' : 'dark';
        }

        return 'dark';
    }

    /**
     * Determine if the theme writes any colour.
     *
     * @return bool
     */
    public function hasColor(): bool
    {
        return $this->depth !== self::NoColor;
    }

    /**
     * Paint the text in a role's colour (accent, success, warning, danger), leaving the background as it is.
     *
     * @param string $text
     * @param string $role
     *
     * @return string
     */
    public function color(string $text, string $role): string
    {
        $code = $this->code($role, false);

        return $code === null || $text === '' ? $text : "\e[{$code}m$text\e[39m";
    }

    /**
     * Get the escape code, which starts the selection's background (or reverse video, without colour or at 16).
     *
     * @return string
     */
    public function selectionStart(): string
    {
        $code = $this->depth === self::NoColor || $this->depth === self::Ansi16 ? '7' : $this->code('selection', true);

        return "\e[{$code}m";
    }

    /**
     * Get the escape code, which ends the selection's background.
     *
     * @return string
     */
    public function selectionEnd(): string
    {
        return $this->depth === self::NoColor || $this->depth === self::Ansi16 ? "\e[27m" : "\e[49m";
    }

    /**
     * Get the SGR parameters of a role's colour at the depth, as foreground or background, or null without colour.
     *
     * @param string $role
     * @param bool $background
     *
     * @return string|null
     */
    public function code(string $role, bool $background): ?string
    {
        $hex = self::PALETTES[$this->scheme][$role] ?? null;

        if ($hex === null || $this->depth === self::NoColor) {
            return null;
        }

        $rgb = self::rgb($hex);

        return match ($this->depth) {
            self::TrueColor => ($background ? '48' : '38') . ";2;$rgb[0];$rgb[1];$rgb[2]",
            self::Ansi256 => ($background ? '48' : '38') . ';5;' . self::nearest256($rgb),
            default => (string) (self::nearest16($rgb, $this->scheme === 'dark') + ($background ? 10 : 0)),
        };
    }

    /**
     * Get the colour of a hex code, such as `#2b45b8`.
     *
     * @param string $hex
     *
     * @return array{0: int, 1: int, 2: int}
     */
    public static function rgb(string $hex): array
    {
        $hex = ltrim($hex, '#');

        return [(int) hexdec(substr($hex, 0, 2)), (int) hexdec(substr($hex, 2, 2)), (int) hexdec(substr($hex, 4, 2))];
    }

    /**
     * Get the nearest of xterm's 256 colours (its 6×6×6 cube and its 24 greys) to the colour.
     *
     * @param array{0: int, 1: int, 2: int} $rgb
     *
     * @return int
     */
    public static function nearest256(array $rgb): int
    {
        $levels = [0, 95, 135, 175, 215, 255];
        $index = function (int $value) use ($levels): int {
            $distances = array_map(fn (int $level) => abs($level - $value), $levels);

            return (int) array_search(min($distances), $distances, true);
        };
        [$r, $g, $b] = array_map($index, $rgb);
        $cube = [$levels[$r], $levels[$g], $levels[$b]];
        $grey = (int) max(0, min(23, round((array_sum($rgb) / 3 - 8) / 10)));
        $greyValue = 8 + $grey * 10;

        return self::distance($rgb, $cube) <= self::distance($rgb, [$greyValue, $greyValue, $greyValue])
            ? 16 + 36 * $r + 6 * $g + $b
            : 232 + $grey;
    }

    /**
     * Get the SGR foreground code of the colour of the 16 with the nearest hue: a bright one on a dark background, a
     * normal one on a light one.
     *
     * @param array{0: int, 1: int, 2: int} $rgb
     * @param bool $bright
     *
     * @return int
     */
    public static function nearest16(array $rgb, bool $bright = true): int
    {
        [$r, $g, $b] = $rgb;
        $max = max($rgb);
        $range = max(1, $max - min($rgb));
        $hue = match ($max) {
            $r => 60 * fmod(($g - $b) / $range + 6, 6),
            $g => 60 * (($b - $r) / $range + 2),
            default => 60 * (($r - $g) / $range + 4),
        };
        $distances = array_map(fn (int $known) => min(abs($hue - $known), 360 - abs($hue - $known)), self::HUES);

        return (int) array_search(min($distances), $distances, true) + ($bright ? 60 : 0);
    }

    /**
     * Get the squared distance of two colours.
     *
     * @param array{0: int, 1: int, 2: int} $first
     * @param array{0: int, 1: int, 2: int} $second
     *
     * @return int
     */
    protected static function distance(array $first, array $second): int
    {
        return ($first[0] - $second[0]) ** 2 + ($first[1] - $second[1]) ** 2 + ($first[2] - $second[2]) ** 2;
    }

    /**
     * Get the relative luminance of a colour, from 0 (black) to 1 (white).
     *
     * @param array{0: int, 1: int, 2: int} $rgb
     *
     * @return float
     */
    public static function luminance(array $rgb): float
    {
        return (0.2126 * $rgb[0] + 0.7152 * $rgb[1] + 0.0722 * $rgb[2]) / 255;
    }
}
