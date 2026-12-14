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
 * it, `Esc`, `n` or Ctrl+C leaves it; a date takes digits and separators, Backspace takes the last one back, Ctrl+U
 * clears it, and one that isn't a date is refused in place (the footer says how to type it, the typing kept). The
 * line drops its keys' words, then the keys, where it doesn't fit; nothing but an absurdly long question is cut.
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
     */
    public function __construct(public readonly string $kind, public readonly string $text, public readonly Closure $then, ?string $date = null)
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
     * Ask a date, with one filled in.
     *
     * @param string $text
     * @param string $date `Y-m-d`.
     * @param Closure(string|null): void $then
     *
     * @return self
     */
    public static function date(string $text, string $date, Closure $then): self
    {
        return new self(self::Date, $text, $then, $date);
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
            if ($this->kind === self::Confirm) {
                return ['yes', null];
            }

            $date = self::dateOf($this->input);

            if ($date === null) {
                $this->error = trans('terminal.app.ask.bad_date', ['format' => trans('terminal.date_hint')]);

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
     * keys; at most the width.
     *
     * @param int $width
     * @param Style $style
     *
     * @return string
     */
    public function line(int $width, Style $style): string
    {
        $head = $this->error === null
            ? $style->accent('?') . ' ' . $style->bold($this->text)
            : $style->color('!', 'danger') . ' ' . $this->error;

        if ($this->kind === self::Date) {
            $head .= ' ' . $style->bold($this->input) . $style->selected(' ');
        }

        $yes = trans('terminal.app.keys.yes');
        $no = trans('terminal.app.keys.no');
        $variants = [
            $style->bold('enter') . ' ' . $style->dim($yes) . '  ' . $style->bold('esc') . ' ' . $style->dim($no),
            $style->bold('enter') . '/' . $style->bold('esc'),
            '',
        ];

        foreach ($variants as $keys) {
            $line = $keys === '' ? $head : $head . '  ' . $keys;

            if (Cells::width($line) <= $width) {
                return $line;
            }
        }

        return $style->truncate($head, $width);
    }
}
