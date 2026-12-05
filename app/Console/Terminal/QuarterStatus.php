<?php

namespace PryTax\Console\Terminal;

use PryTax\Helpers\Decimal;

/**
 * Class QuarterStatus.
 *
 * A quarter's status on the terminal, from the states, which `TaxReconciler` gives each tax of it (`future`,
 * `current`, `closed` once the running balance covers it, `due`, `overdue` after its deadline), so the terminal
 * computes no tax of its own: the current quarter is in progress; else overdue when a tax is, due when a tax is, with
 * the earliest deadline among those; else nothing owed (a dash) when no tax owed anything; else paid.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
final class QuarterStatus
{
    /**
     * The current quarter, which isn't over yet.
     *
     * @var string
     */
    public const string InProgress = 'in_progress';

    /**
     * A tax is past its deadline and not covered.
     *
     * @var string
     */
    public const string Overdue = 'overdue';

    /**
     * A tax is still to pay before its deadline.
     *
     * @var string
     */
    public const string Due = 'due';

    /**
     * Every tax, which was owed, is covered.
     *
     * @var string
     */
    public const string Paid = 'paid';

    /**
     * Nothing was owed (or the quarter isn't tracked).
     *
     * @var string
     */
    public const string None = 'none';

    /**
     * Get the status of a quarter and the deadline it names: the earliest one of the taxes overdue or due, or null.
     *
     * @param bool $isCurrent
     * @param array<string, array{owed: string, due_at: string, state: string}|null> $taxes The reconciler's quarter of each tax, by type, or null for a tax not tracked in it.
     *
     * @return array{status: string, due_at: string|null}
     */
    public static function of(bool $isCurrent, array $taxes): array
    {
        if ($isCurrent) {
            return ['status' => self::InProgress, 'due_at' => null];
        }

        $taxes = array_filter($taxes);

        foreach ([self::Overdue, self::Due] as $state) {
            $dates = array_column(array_filter($taxes, fn (array $tax) => $tax['state'] === $state), 'due_at');

            if ($dates !== []) {
                return ['status' => $state, 'due_at' => min($dates)];
            }
        }

        $owes = array_any($taxes, fn (array $tax) => !Decimal::of($tax['owed'])->isZero());

        return ['status' => $owes ? self::Paid : self::None, 'due_at' => null];
    }
}
