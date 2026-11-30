<?php

namespace PryTax\Enums;

use Core\Enums\Interfaces\BaseEnumInterface;
use Core\Enums\Traits\BaseEnum;

/**
 * Enum InvoiceDateFormat.
 *
 * How the dates of a contract's invoices are written, in the PDF and the payment purpose (design.md §4.1): the month
 * as a word in the invoice's language (`Feb 18, 2025`, `18 лютого 2025`, the default), the day first with a short
 * month (`18 Feb 2025`, `18 лют 2025`), or in digits (`18.02.2025`, `18/02/2025`, `02/18/2025`, `2025-02-18`).
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Enums
 */
enum InvoiceDateFormat: string implements BaseEnumInterface
{
    use BaseEnum;

    case Written = 'written';
    case DayMonthYear = 'day_month_year';
    case Dotted = 'dotted';
    case Slashed = 'slashed';
    case UsSlashed = 'us_slashed';
    case Iso = 'iso';

    /**
     * Get the format of PHP's date() for the language, whose month names Carbon's translatedFormat() writes.
     *
     * @param string $locale
     *
     * @return string
     */
    public function pattern(string $locale): string
    {
        return match ($this) {
            self::Written => $locale === 'uk' ? 'j F Y' : 'M j, Y',
            self::DayMonthYear => 'j M Y',
            self::Dotted => 'd.m.Y',
            self::Slashed => 'd/m/Y',
            self::UsSlashed => 'm/d/Y',
            self::Iso => 'Y-m-d',
        };
    }
}
