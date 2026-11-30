<?php

namespace PryTax\Services\Invoices;

use Closure;
use PryTax\Models\Invoice;

/**
 * Class InvoiceFileNamer.
 *
 * Names the PDF of an invoice by its contract's template (design.md §4.1), such as `{surname}_{name}_Invoice_{year}_
 * {month_xx}`, so the file arrives named as the client wants it: the ФОП's name and surname in the invoice's language,
 * the year and month of the last day of its period, which the invoice is for (`2025`, `2`, or in two digits `25`,
 * `02`), the day of its issue date (`8`, `08`), and its number. Without a template, the file is named by the number.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Services\Invoices
 */
class InvoiceFileNamer
{
    /**
     * The pattern of a placeholder: `{year}`.
     *
     * @var string
     */
    public const string PATTERN = '/\{([a-z_]+)\}/';

    /**
     * Placeholders, which a template may use.
     *
     * @var array<int, string>
     */
    public const array PLACEHOLDERS = ['name', 'surname', 'year', 'year_xx', 'month', 'month_xx', 'date', 'date_xx', 'number'];

    /**
     * Characters, which a file name can't have on Windows, macOS or Linux.
     *
     * @var string
     */
    public const string FORBIDDEN = '/[\/\\\\:*?"<>|\x00-\x1F\x7F]/u';

    /**
     * The longest name, without the extension.
     *
     * @var int
     */
    public const int MAX_LENGTH = 150;

    /**
     * Get the values of the placeholders for the invoice in the language: the name and surname of the ФОП, whose
     * Ukrainian name is written surname first («Мирчук Микола Петрович») and English one first name first («Mykola
     * Myrchuk», its last word the surname), the year and month (1–12) of the last day of its period, so a December
     * issued in January is still December, the day (1–31) of its issue date, each also in two digits (`25`, `02`,
     * `08`), and its number (the preview number of a draft).
     *
     * @param Invoice $invoice
     * @param string $locale
     *
     * @return array<string, string>
     */
    public function values(Invoice $invoice, string $locale): array
    {
        $invoice->loadMissing('profile');
        // An English invoice without the English name prints the Ukrainian one, written surname first
        $surnameFirst = $locale === 'uk' || blank($invoice->profile->full_name_en);
        [$name, $surname] = self::nameAndSurname($invoice->profile->nameIn($locale), $surnameFirst);

        return [
            'name' => $name,
            'surname' => $surname,
            'year' => $invoice->period_end->format('Y'),
            'year_xx' => $invoice->period_end->format('y'),
            'month' => $invoice->period_end->format('n'),
            'month_xx' => $invoice->period_end->format('m'),
            'date' => $invoice->issued_at->format('j'),
            'date_xx' => $invoice->issued_at->format('d'),
            'number' => (string) ($invoice->number ?? $invoice->number_preview),
        ];
    }

    /**
     * Split a full name into the first name and the surname: one written surname first (Ukrainian: «Мирчук Микола
     * Петрович») has them as its first two words; one written first name first (English: «Mykola Myrchuk») as its
     * first and last.
     *
     * @param string $fullName
     * @param bool $surnameFirst
     *
     * @return array{0: string, 1: string}
     */
    public static function nameAndSurname(string $fullName, bool $surnameFirst): array
    {
        $words = preg_split('/\s+/u', trim($fullName), -1, PREG_SPLIT_NO_EMPTY) ?: [];

        if ($surnameFirst) {
            return [$words[1] ?? '', $words[0] ?? ''];
        }

        return [$words[0] ?? '', count($words) > 1 ? (string) end($words) : ''];
    }

    /**
     * Get the file name of the invoice's PDF, with its extension: its contract's template filled in the language of
     * its snapshot, or its number without a template (or when the template leaves nothing).
     *
     * @param Invoice $invoice
     *
     * @return string
     */
    public function forInvoice(Invoice $invoice): string
    {
        $invoice->loadMissing('contract');
        $template = $invoice->contract?->invoice_file_name;
        $locale = (string) data_get($invoice->snapshot, 'locale', 'en');
        $name = filled($template) ? $this->clean($this->render($template, $this->values($invoice, $locale))) : '';

        return ($name !== '' ? $name : $this->clean((string) ($invoice->number ?? 'invoice'))) . '.pdf';
    }

    /**
     * Fill in the template's placeholders; an unknown one stays as it is.
     *
     * @param string $template
     * @param array<string, string> $values
     *
     * @return string
     */
    public function render(string $template, array $values): string
    {
        return (string) preg_replace_callback(self::PATTERN, fn (array $match) => $values[$match[1]] ?? $match[0], $template);
    }

    /**
     * Make a file name of the text: the characters, which a file name can't have, become dashes, spaces are
     * collapsed, an extension `.pdf` typed in the template is dropped (it is added once), and the name is cut to its
     * longest length.
     *
     * @param string $name
     *
     * @return string
     */
    public function clean(string $name): string
    {
        $name = (string) preg_replace(self::FORBIDDEN, '-', $name);
        $name = (string) preg_replace('/\s+/u', ' ', $name);
        $name = (string) preg_replace('/\.pdf$/i', '', trim($name));

        return trim(mb_substr(trim($name, ' .'), 0, self::MAX_LENGTH), ' .');
    }

    /**
     * Get the placeholders of the template, which aren't in the whitelist.
     *
     * @param string $template
     *
     * @return array<int, string>
     */
    public function unknownPlaceholders(string $template): array
    {
        preg_match_all(self::PATTERN, $template, $matches);

        return array_values(array_unique(array_diff($matches[1], self::PLACEHOLDERS)));
    }

    /**
     * Rule: the template uses the whitelisted placeholders only, and none of the characters a file name can't have.
     *
     * @return Closure
     */
    public function templateRule(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            if (!is_string($value)) {
                return;
            }

            $unknown = $this->unknownPlaceholders($value);

            if (!empty($unknown)) {
                $fail(__('The file name has unknown placeholders: :placeholders.', [
                    'placeholders' => implode(', ', array_map(fn (string $name) => '{' . $name . '}', $unknown)),
                ]));
            } elseif (preg_match(self::FORBIDDEN, $value)) {
                $fail(__('The file name can\'t have any of these characters: / \\ : * ? " < > |'));
            }
        };
    }
}
