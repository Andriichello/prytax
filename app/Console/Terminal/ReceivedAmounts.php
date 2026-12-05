<?php

namespace PryTax\Console\Terminal;

use PryTax\Helpers\Decimal;
use PryTax\Models\Payment;
use PryTax\Models\Refund;

/**
 * Class ReceivedAmounts.
 *
 * What the current ФОП received in each currency, by the quarter of the income (`period_year`, `period_quarter`):
 * its receipts' amounts less its refunds', in the receipts' own currencies, as a client's page counts them
 * (`ClientStats`). Two grouped queries for every year at once. It is no tax: the UAH figures come from the services.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class ReceivedAmounts
{
    /**
     * Get the amounts received, by year and quarter, each list by currency (alphabetically).
     *
     * @return array<int, array<int, list<array{currency: string, amount: string}>>>
     */
    public function byQuarter(): array
    {
        $sums = [];

        $add = function (iterable $rows, bool $negate) use (&$sums): void {
            foreach ($rows as $row) {
                $amount = Decimal::of((string) $row->total);
                $key = &$sums[(int) $row->period_year][(int) $row->period_quarter][(string) $row->currency];
                $key = ($key ?? Decimal::zero())->plus($negate ? $amount->negated() : $amount);
                unset($key);
            }
        };

        $add(Payment::query()->groupBy('period_year', 'period_quarter', 'currency')->selectRaw('period_year, period_quarter, currency, SUM(amount) as total')->get(), false);
        $add(Refund::query()->groupBy('period_year', 'period_quarter', 'currency')->selectRaw('period_year, period_quarter, currency, SUM(amount) as total')->get(), true);

        return array_map(fn (array $quarters) => array_map(function (array $currencies) {
            ksort($currencies);

            return array_values(array_map(fn (string $currency, $amount) => ['currency' => $currency, 'amount' => Decimal::money($amount)], array_keys($currencies), $currencies));
        }, $quarters), $sums);
    }

    /**
     * Add up lists of amounts by currency, such as a year's quarters.
     *
     * @param iterable<int, list<array{currency: string, amount: string}>> $lists
     *
     * @return list<array{currency: string, amount: string}>
     */
    public static function total(iterable $lists): array
    {
        $sums = [];

        foreach ($lists as $list) {
            foreach ($list as $item) {
                $sums[$item['currency']] = ($sums[$item['currency']] ?? Decimal::zero())->plus(Decimal::of($item['amount']));
            }
        }

        ksort($sums);

        return array_values(array_map(fn (string $currency, $amount) => ['currency' => $currency, 'amount' => Decimal::money($amount)], array_keys($sums), $sums));
    }
}
