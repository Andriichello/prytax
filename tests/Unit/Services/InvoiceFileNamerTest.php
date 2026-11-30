<?php

namespace Tests\Unit\Services;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use PryTax\Services\Invoices\InvoiceFileNamer;

/**
 * Class InvoiceFileNamerTest.
 *
 * The first name and the surname of the ФОП, which an invoice's file name takes: the Ukrainian name is written surname
 * first, the English one first name first, its last word the surname.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Unit\Services
 */
class InvoiceFileNamerTest extends TestCase
{
    /**
     * Full names, their order, and the first name and surname they give.
     *
     * @return array<string, array{0: string, 1: bool, 2: string, 3: string}>
     */
    public static function names(): array
    {
        return [
            'English' => ['Mykola Myrchuk', false, 'Mykola', 'Myrchuk'],
            'English with a middle name' => ['  Mykola  Petro Myrchuk ', false, 'Mykola', 'Myrchuk'],
            'English of one word' => ['Mykola', false, 'Mykola', ''],
            'Ukrainian with the patronymic' => ['Мирчук Микола Петрович', true, 'Микола', 'Мирчук'],
            'empty' => ['', true, '', ''],
        ];
    }

    /**
     * Test that a full name is split in its order.
     *
     * @param string $fullName
     * @param bool $surnameFirst
     * @param string $name
     * @param string $surname
     *
     * @return void
     */
    #[DataProvider('names')]
    public function testSplitsTheFullNameInItsOrder(string $fullName, bool $surnameFirst, string $name, string $surname): void
    {
        $this->assertSame([$name, $surname], InvoiceFileNamer::nameAndSurname($fullName, $surnameFirst));
    }
}
