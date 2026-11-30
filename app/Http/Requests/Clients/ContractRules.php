<?php

namespace PryTax\Http\Requests\Clients;

use Closure;
use Illuminate\Validation\Rule;
use PryTax\Enums\InvoiceDateFormat;
use PryTax\Http\Requests\Traits\ScopesToProfile;
use PryTax\Services\Invoices\InvoiceFileNamer;

/**
 * Trait ContractRules.
 *
 * Rules of a contract's fields with its hourly rates, whose charge types must be the client's, and of which only one
 * starts on a date for a charge type (or the contract's default). The client is read from the route, as the parents
 * aren't resolved yet, when the rules are made.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Http\Requests\Clients
 */
trait ContractRules
{
    use ScopesToProfile;

    /**
     * The payer's details, besides its name, which mean nothing without it.
     *
     * @var array<int, string>
     */
    protected const array PAYER_DETAILS = [
        'payer_name_uk',
        'payer_country',
        'payer_vat_number',
        'payer_address',
        'payer_tax_id',
        'payer_email',
    ];

    /**
     * Get the rules of the fields, each prefixed with the given presence rule.
     *
     * @param string $presence
     *
     * @return array
     */
    protected function contractRules(string $presence): array
    {
        return [
            'name' => [$presence, 'string', 'max:255'],
            'number' => ['sometimes', 'nullable', 'string', 'max:64'],
            'subject' => ['sometimes', 'nullable', 'string', 'max:100'],
            'started_at' => [$presence, 'date'],
            'ends_at' => ['sometimes', 'nullable', 'date', 'after_or_equal:started_at'],
            'currency' => [$presence, 'string', 'size:3', 'alpha'],
            'payment_terms_days' => ['sometimes', 'nullable', 'integer', 'min:0', 'max:365'],
            'description_template' => ['sometimes', 'nullable', 'string', 'max:1000'],
            'invoice_file_name' => ['sometimes', 'nullable', 'string', 'max:' . InvoiceFileNamer::MAX_LENGTH, app(InvoiceFileNamer::class)->templateRule()],
            'invoice_date_format' => ['sometimes', 'nullable', Rule::enum(InvoiceDateFormat::class)],
            'invoice_period_wrapped' => ['sometimes', 'boolean'],
            // The company, which pays the invoices instead of the client, with the details they print for it
            'payer_name' => ['sometimes', 'nullable', 'string', 'max:255'],
            'payer_name_uk' => ['sometimes', 'nullable', 'string', 'max:255'],
            'payer_country' => ['sometimes', 'nullable', 'string', 'size:2', 'alpha'],
            'payer_vat_number' => ['sometimes', 'nullable', 'string', 'max:32'],
            'payer_address' => ['sometimes', 'nullable', 'array:text'],
            'payer_address.text' => ['required_with:payer_address', 'string', 'max:1000'],
            'payer_tax_id' => ['sometimes', 'nullable', 'string', 'max:64'],
            'payer_email' => ['sometimes', 'nullable', 'email', 'max:255'],
            'is_active' => ['sometimes', 'boolean'],
            'rates' => ['sometimes', 'array', 'max:50', $this->distinctRates()],
            'rates.*.charge_type_id' => [
                'nullable',
                'integer',
                $this->existsInProfile('charge_types')->where('client_id', (int) $this->route('client')),
            ],
            'rates.*.effective_from' => ['required', 'date'],
            'rates.*.hourly_rate' => ['required', ...$this->moneyRules(false)],
        ];
    }

    /**
     * Rule: no two rates have the same charge type (or none) and start date, which the database refuses too.
     *
     * @return Closure
     */
    protected function distinctRates(): Closure
    {
        return function (string $attribute, mixed $value, Closure $fail) {
            $keys = collect(is_array($value) ? $value : [])
                ->filter(fn (mixed $rate) => is_array($rate) && is_string($rate['effective_from'] ?? null))
                ->map(fn (array $rate) => (int) ($rate['charge_type_id'] ?? 0) . '@' . substr($rate['effective_from'], 0, 10));

            if ($keys->count() !== $keys->unique()->count()) {
                $fail(__('Two rates have the same work type and start date.'));
            }
        };
    }

    /**
     * Normalize the currencies, the payer's country and the rates. A payer's name, which is emptied, empties the
     * payer's details too, so the client is billed again with none of them left behind.
     *
     * @return array
     */
    protected function overrides(): array
    {
        $overrides = $this->normalizedMoney(['rates.*.hourly_rate']);

        foreach (['currency', 'payer_country'] as $field) {
            if (is_string($this->input($field))) {
                $overrides[$field] = strtoupper($this->input($field));
            }
        }

        if ($this->exists('payer_name') && blank($this->input('payer_name'))) {
            foreach (self::PAYER_DETAILS as $field) {
                $overrides[$field] = null;
            }
        }

        return $overrides;
    }
}
