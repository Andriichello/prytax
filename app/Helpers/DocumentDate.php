<?php

namespace PryTax\Helpers;

use Carbon\CarbonImmutable;
use Carbon\CarbonInterface;
use PryTax\Enums\InvoiceDateFormat;

/**
 * Class DocumentDate.
 *
 * Formats the dates of an invoice's document in its language and its contract's date format (design.md §4.1): by
 * default `Oct 31, 2026` in English and `31 жовтня 2026` in Ukrainian (the month in the genitive, as Carbon's Ukrainian
 * `F` gives it after a day), or `31.10.2026` and the like. The PDF and the payment purpose share it, so the two never
 * write a date two ways. The language is passed, never taken from the application's, which a request sets to its
 * user's.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Helpers
 */
class DocumentDate
{
    /**
     * Format the date in the language and the format (the month as a word, when none is given), or give an empty
     * string for none. A format, which isn't known (a snapshot of a removed one), writes the month as a word.
     *
     * @param CarbonInterface|string|null $date
     * @param string $locale
     * @param InvoiceDateFormat|string|null $format
     *
     * @return string
     */
    public static function format(CarbonInterface|string|null $date, string $locale, InvoiceDateFormat|string|null $format = null): string
    {
        if ($date === null || $date === '') {
            return '';
        }

        $format = is_string($format) ? InvoiceDateFormat::tryFrom($format) : $format;

        return CarbonImmutable::parse($date)->locale($locale)
            ->translatedFormat(($format ?? InvoiceDateFormat::Written)->pattern($locale));
    }
}
