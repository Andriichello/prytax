<?php

namespace Tests\Unit\Helpers;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PryTax\Enums\InvoiceDateFormat;
use PryTax\Helpers\DocumentDate;

/**
 * Class DocumentDateTest.
 *
 * The dates of an invoice in its language and its contract's date format (design.md §4.1): the month as a word by
 * default, or in digits, whatever the language.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Unit\Helpers
 */
class DocumentDateTest extends TestCase
{
    /**
     * Formats with the date they write in English and in Ukrainian.
     *
     * @return array<string, array{0: string|null, 1: string, 2: string}>
     */
    public static function formats(): array
    {
        return [
            'none' => [null, 'Feb 18, 2025', '18 лютого 2025'],
            'an unknown one' => ['removed', 'Feb 18, 2025', '18 лютого 2025'],
            'written' => ['written', 'Feb 18, 2025', '18 лютого 2025'],
            'day, month and year' => ['day_month_year', '18 Feb 2025', '18 лют 2025'],
            'dotted' => ['dotted', '18.02.2025', '18.02.2025'],
            'slashed' => ['slashed', '18/02/2025', '18/02/2025'],
            'US slashed' => ['us_slashed', '02/18/2025', '02/18/2025'],
            'ISO' => ['iso', '2025-02-18', '2025-02-18'],
        ];
    }

    /**
     * Test that the format writes the date in either language.
     *
     * @param string|null $format
     * @param string $english
     * @param string $ukrainian
     *
     * @return void
     */
    #[DataProvider('formats')]
    public function testWritesTheDateInTheFormatAndLanguage(?string $format, string $english, string $ukrainian): void
    {
        $this->assertSame($english, DocumentDate::format('2025-02-18', 'en', $format));
        $this->assertSame($ukrainian, DocumentDate::format('2025-02-18', 'uk', $format));
        $this->assertSame('', DocumentDate::format(null, 'en', InvoiceDateFormat::Dotted));
    }
}
