<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use PryTax\Helpers\Decimal;
use PryTax\Helpers\MoneyFormatter;

/**
 * Class TerminalText.
 *
 * How the terminal writes its figures, in the current language (`lang/<locale>/terminal.php`): amounts as the ФОП's
 * screens do (its `display.money_format`), dates, quarters (`III кв. 2026`, `Q3 2026`), rates as percents, amounts
 * per currency, and a quarter's status in words (`сплатити до 19.11.2026`), which stay readable without colour.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class TerminalText
{
    /**
     * The quarters' Roman numerals.
     *
     * @var array<int, string>
     */
    protected const array ROMAN = [1 => 'I', 2 => 'II', 3 => 'III', 4 => 'IV'];

    /**
     * TerminalText constructor.
     *
     * @param MoneyFormatter $money
     */
    public function __construct(protected MoneyFormatter $money) {}

    /**
     * Get the text of a ФОП, as its data describes it (`OverviewData::profileOf`).
     *
     * @param array{money_format?: string|null} $profile
     *
     * @return self
     */
    public static function of(array $profile): self
    {
        return new self(MoneyFormatter::of($profile['money_format'] ?? null));
    }

    /**
     * Write an amount, or a dash for none.
     *
     * @param string|null $amount
     *
     * @return string
     */
    public function money(?string $amount): string
    {
        return $amount === null ? trans('terminal.dash') : $this->money->amount($amount);
    }

    /**
     * Write a date (`Y-m-d`, or an ISO 8601 moment), or a dash for none.
     *
     * @param string|null $date
     *
     * @return string
     */
    public function date(?string $date): string
    {
        return $date === null ? trans('terminal.dash') : CarbonImmutable::parse($date)->format(trans('terminal.date_format'));
    }

    /**
     * Write a moment with its time, such as `05.12.2026 12:31`.
     *
     * @param string $moment
     *
     * @return string
     */
    public function moment(string $moment): string
    {
        return CarbonImmutable::parse($moment)->format(trans('terminal.date_format') . ' H:i');
    }

    /**
     * Write a quarter, with its year when given.
     *
     * @param int $quarter
     * @param int|null $year
     *
     * @return string
     */
    public function quarter(int $quarter, ?int $year = null): string
    {
        $replace = ['roman' => self::ROMAN[$quarter] ?? (string) $quarter, 'number' => $quarter, 'year' => $year];

        return $year === null ? trans('terminal.quarter', $replace) : trans('terminal.quarter_of_year', $replace);
    }

    /**
     * Write a rate (a fraction, such as `0.0500`) as a percent without trailing zeros, such as `5`.
     *
     * @param string $rate
     *
     * @return string
     */
    public function percent(string $rate): string
    {
        $percent = (string) Decimal::of($rate)->multipliedBy(100)->toScale(2);

        return rtrim(rtrim($percent, '0'), '.');
    }

    /**
     * Write amounts per currency, such as `1 200.00 EUR, 7 492.50 USD`, or a dash for none.
     *
     * @param list<array{currency: string, amount: string}> $amounts
     *
     * @return string
     */
    public function amounts(array $amounts): string
    {
        return $amounts === []
            ? trans('terminal.dash')
            : implode(', ', array_map(fn (array $item) => $this->money->amount($item['amount']) . ' ' . $item['currency'], $amounts));
    }

    /**
     * Write a quarter's status (`QuarterStatus`) with its deadline.
     *
     * @param string $status
     * @param string|null $dueAt
     *
     * @return string
     */
    public function status(string $status, ?string $dueAt): string
    {
        return trans("terminal.status.$status", ['date' => $this->date($dueAt)]);
    }

    /**
     * Write a quarter's status (`QuarterStatus`) with its deadline, shortly, for a narrow column (`до 19.11.2026`).
     *
     * @param string $status
     * @param string|null $dueAt
     *
     * @return string
     */
    public function shortStatus(string $status, ?string $dueAt): string
    {
        return trans("terminal.app.status.$status", ['date' => $this->date($dueAt)]);
    }

    /**
     * Get the title of a ФОП's screen, such as `PryTax · Коваленко О. П. · ФОП 3 група`, with a suffix when given.
     *
     * @param array{short_name: string, tax_group: string, is_active: bool} $profile
     * @param string|null $suffix
     *
     * @return string
     */
    public static function title(array $profile, ?string $suffix = null): string
    {
        return implode(' · ', array_filter([
            'PryTax',
            $profile['short_name'] . ($profile['is_active'] ? '' : ' (' . trans('terminal.closed') . ')'),
            trans('terminal.group', ['group' => $profile['tax_group']]),
            $suffix,
        ]));
    }

    /**
     * Say that the terminal user's role doesn't allow a write, naming the role where it is known: «Роль користувача
     * термінала (перегляд) не дозволяє створювати інвойси.»
     *
     * @param string $what `create_invoice`, `change_invoice`, `receipt`, `tax_pay`, `tax_undo`, `declaration` or `write`.
     * @param string|null $role The role's name (`owner`, `accountant`, `viewer`), or null.
     *
     * @return string
     */
    public static function roleRefuses(string $what, ?string $role): string
    {
        $named = $role === null ? null : trans("terminal.role.names.$role");
        $what = trans("terminal.role.what.$what");

        return $named === null || $named === "terminal.role.names.$role"
            ? trans('terminal.role.refuses_bare', ['what' => $what])
            : trans('terminal.role.refuses', ['role' => $named, 'what' => $what]);
    }
}
