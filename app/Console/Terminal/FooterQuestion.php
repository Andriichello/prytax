<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use Closure;
use Laravel\Prompts\Key;
use Throwable;

/**
 * Class FooterQuestion.
 *
 * One question the full-screen app asks on its footer line before a write (R4): yes or no, or a date with one filled
 * in (today), typed in the ФОП's date format as the screens show dates (`terminal.date_format`). `Enter` or `y` does
 * it, `Esc`, `n` or Ctrl+C leaves it; a write that can't be taken back (the declaration submitted) is done only by
 * `y`, and Enter then says so. A date takes digits and separators, Backspace takes the last one back, Ctrl+U clears
 * it, and one that isn't a date, or is after today, is refused in place (the footer says why, the typing kept). The
 * line drops its keys' words where they don't fit, never the keys; a question wider than the line (a summary of many
 * lines paid) wraps onto up to four lines (more where the app gives them), the date and the keys after its last, the
 * keys on a line of their own where they don't fit beside it; nothing but an absurdly long question is cut.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class FooterQuestion
{
    /**
     * A question answered yes or no.
     *
     * @var string
     */
    public const string Confirm = 'confirm';

    /**
     * A question answered with a date.
     *
     * @var string
     */
    public const string Date = 'date';

    /**
     * The date typed so far.
     *
     * @var string
     */
    public string $input = '';

    /**
     * Why the date typed was refused, until the next key, or null.
     *
     * @var string|null
     */
    public ?string $error = null;

    /**
     * FooterQuestion constructor.
     *
     * @param string $kind `confirm` or `date`.
     * @param string $text The question, naming what it changes, such as «Заморозити чернетку наст. BL-2026-11-30-14?».
     * @param Closure(string|null): void $then What a yes does, given the date (`Y-m-d`) of a date's question.
     * @param string|null $date The date filled in (`Y-m-d`), for a date's question.
     * @param bool $yesOnly Whether only `y` does it (not Enter): a write that can't be taken back.
     */
    public function __construct(public readonly string $kind, public readonly string $text, public readonly Closure $then, ?string $date = null, public readonly bool $yesOnly = false)
    {
        $this->input = $date === null ? '' : CarbonImmutable::parse($date)->format(trans('terminal.date_format'));
    }

    /**
     * Ask yes or no.
     *
     * @param string $text
     * @param Closure(string|null): void $then
     *
     * @return self
     */
    public static function confirm(string $text, Closure $then): self
    {
        return new self(self::Confirm, $text, $then);
    }

    /**
     * Ask a date, with one filled in: no later than today.
     *
     * @param string $text
     * @param string $date `Y-m-d`.
     * @param Closure(string|null): void $then
     * @param bool $yesOnly Whether only `y` does it (not Enter): a write that can't be taken back.
     *
     * @return self
     */
    public static function date(string $text, string $date, Closure $then, bool $yesOnly = false): self
    {
        return new self(self::Date, $text, $then, $date, $yesOnly);
    }

    /**
     * Handle a key, and get the answer once there is one: `yes` with the date (`Y-m-d`, or null for a yes or no), or
     * `no`; null while it is still asked.
     *
     * @param string $key
     *
     * @return array{0: string, 1: string|null}|null
     */
    public function handle(string $key): ?array
    {
        $this->error = null;

        if (in_array($key, [Key::ESCAPE, 'n', 'N', Key::CTRL_C, Key::CTRL_D], true)) {
            return ['no', null];
        }

        if (in_array($key, [Key::ENTER, "\r", 'y', 'Y'], true)) {
            if ($this->yesOnly && !in_array($key, ['y', 'Y'], true)) {
                $this->error = trans('terminal.app.ask.press_y');

                return null;
            }

            if ($this->kind === self::Confirm) {
                return ['yes', null];
            }

            $date = self::dateOf($this->input);

            if ($date === null) {
                $this->error = trans('terminal.app.ask.bad_date', ['format' => trans('terminal.date_hint')]);

                return null;
            }

            $today = CarbonImmutable::today();

            if ($date > $today->toDateString()) {
                $this->error = trans('terminal.app.ask.future', ['today' => $today->format(trans('terminal.date_format'))]);

                return null;
            }

            return ['yes', $date];
        }

        if ($this->kind === self::Date) {
            match (true) {
                in_array($key, [Key::BACKSPACE, "\x08"], true) => $this->input = mb_substr($this->input, 0, -1),
                $key === Key::CTRL_U => $this->input = '',
                (bool) preg_match('/^[0-9.\/-]$/', $key) && mb_strlen($this->input) < 10 => $this->input .= $key,
                default => null,
            };
        }

        return null;
    }

    /**
     * Get the date of what was typed in the ФОП's date format (`Y-m-d`), or null when it isn't one.
     *
     * @param string $typed
     *
     * @return string|null
     */
    public static function dateOf(string $typed): ?string
    {
        $typed = trim($typed);

        if ($typed === '') {
            return null;
        }

        try {
            $date = CarbonImmutable::createFromFormat('!' . trans('terminal.date_format'), $typed);
        } catch (Throwable) {
            return null;
        }

        $errors = CarbonImmutable::getLastErrors();

        if ($date === null || ($errors !== false && ($errors['warning_count'] > 0 || $errors['error_count'] > 0)) || $date->year < 2000 || $date->year > 2100) {
            return null;
        }

        return $date->toDateString();
    }

    /**
     * Get the footer's line: the question (and the date typed, with a cursor), or why the date was refused, then the
     * keys (`y` for Enter where only `y` does it); at most the width. Where the question and its keys don't fit on
     * one line, its lines, joined by a newline: the text wrapped at words onto up to `$lines` lines (the last cut, only
     * where it is longer still), the date typed after the last, and the keys after it where they fit, else on a line
     * of their own (or, with no line left, after the last cut short: the keys are never left out).
     *
     * @param int $width
     * @param Style $style
     * @param int $lines The most lines it may take, at least 4.
     *
     * @return string
     */
    public function line(int $width, Style $style, int $lines = 4): string
    {
        $most = max(4, $lines);
        $mark = $this->error === null ? $style->accent('?') : $style->color('!', 'danger');
        $text = $this->error ?? $this->text;
        $input = $this->kind === self::Date ? ' ' . $style->bold($this->input) . $style->selected(' ') : '';
        // A no-break space keeps words together where the question wraps; on one line it is a space
        $spaced = str_replace("\u{00A0}", ' ', $text);
        $head = $mark . ' ' . ($this->error === null ? $style->bold($spaced) : $spaced) . $input;

        $yes = trans('terminal.app.keys.yes');
        $no = trans('terminal.app.keys.no');
        $enter = $this->yesOnly ? 'y' : 'enter';
        $variants = [
            $style->bold($enter) . ' ' . $style->dim($yes) . '  ' . $style->bold('esc') . ' ' . $style->dim($no),
            $style->bold($enter) . '/' . $style->bold('esc'),
        ];

        foreach ($variants as $keys) {
            if (Cells::width($head . '  ' . $keys) <= $width) {
                return $head . '  ' . $keys;
            }
        }

        $lines = $style->flow([[$text, $this->error === null ? 'bold' : null]], max(1, $width - 2), 0);

        if (count($lines) > $most) {
            $lines = [...array_slice($lines, 0, $most - 1), $style->truncate(implode(' ', array_slice($lines, $most - 1)), $width - 2)];
        }

        $last = array_key_last($lines);

        if ($input !== '' && Cells::width($lines[$last] . $input) > $width - 2 && count($lines) < $most) {
            $lines[] = ltrim($input);
            $input = '';
            $last++;
        }

        // The keys after the date, else on a line of their own, else (no line left) after the last line cut short
        $fits = array_values(array_filter($variants, fn (string $keys) => Cells::width($lines[$last] . $input . '  ' . $keys) <= $width - 2));

        if ($fits === [] && count($lines) < $most) {
            $lines[$last] .= $input;
            $lines[] = Cells::width($variants[0]) <= $width - 2 ? $variants[0] : $variants[1];
        } else {
            $keys = '  ' . ($fits[0] ?? $variants[1]);
            $room = $width - 2 - Cells::width($input . $keys);

            if (Cells::width($lines[$last]) > $room) {
                $lines[$last] = $style->truncate($lines[$last], max(1, $room));
            }

            $lines[$last] .= $input . $keys;
        }

        return implode("\n", array_map(fn (string $line, int $index) => ($index === 0 ? $mark : ' ') . ' ' . $line, $lines, array_keys($lines)));
    }
}
