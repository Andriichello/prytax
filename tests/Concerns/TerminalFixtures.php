<?php

namespace Tests\Concerns;

use Core\Models\User;
use PryTax\Console\Terminal\ApiAnswer;
use PryTax\Console\Terminal\NewInvoice;
use PryTax\Console\Terminal\NewReceipt;
use PryTax\Console\Terminal\QuarterTaxes;
use PryTax\Console\Terminal\TerminalException;
use PryTax\Console\Terminal\TerminalFileSource;
use PryTax\Console\Terminal\TerminalSession;
use PryTax\Console\Terminal\TerminalSource;
use PryTax\Console\Terminal\TerminalWriter;
use PryTax\Models\Account;
use PryTax\Models\Client;
use PryTax\Models\Contract;
use PryTax\Models\Integration;
use PryTax\Models\Invoice;
use PryTax\Models\Profile;
use PryTax\Services\Invoices\InvoiceFreezer;
use PryTax\Services\Invoices\InvoiceWriter;

/**
 * Trait TerminalFixtures.
 *
 * Fixed data of the terminal's screens, shaped as `OverviewData`, `QuarterData`, `InvoicesData` and `InvoiceData` give
 * it: a ФОП with two whole years (2025 and 2026, today 5 December 2026), its quarters paid, due, overdue, in progress
 * or owing nothing, a quarter's tax lines of every kind (unpaid, overdue, sent, paid, failed, of a receipt with and
 * without a client, of ЄСВ's month, of a whole quarter), its invoices of every status (overdue ones, a draft's preview number, an uploaded one without a
 * number, long names, items and file names), amounts in the `space_dot` format (grouped by U+202F); a source of them
 * for the full-screen app (and one that writes, recording its writes, and reads a PDF); the terminal's integration
 * turned on for a user, with a session through it; and, in the database (with `ActsInProfiles`), a client whose monthly
 * invoice has two hour lines of projects and work types, as the owner's main client's has.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package Tests\Concerns
 */
trait TerminalFixtures
{
    /**
     * Turn the terminal's integration of the user's organization on, by the user, acting as them unless another
     * user is named; with changes allowed, and some ФОП only, when asked.
     *
     * @param User $user
     * @param bool $writes
     * @param list<int>|null $profileIds
     * @param User|null $actor
     *
     * @return Integration
     */
    protected function turnTerminalOn(User $user, bool $writes = false, ?array $profileIds = null, ?User $actor = null): Integration
    {
        $factory = Integration::factory()->terminal()->enabled($user);

        return ($writes ? $factory->writes($user) : $factory)->create(['acting_user_id' => $actor?->id, 'profile_ids' => $profileIds]);
    }

    /**
     * Create, in the database, a client with work types and projects, as the owner's main client: Billable (45.00 an
     * hour from 13.04.2023, 50.00 from 01.11.2026) and Overhead (35.00), projects PROTO and CORE, the contract's own
     * rate 45.00; and its invoice for October 2026, frozen, with two hour lines: PROTO · Billable 80 h at 45.00 and
     * CORE · Overhead 6.5 h at 35.00 (3 827.50 USD).
     *
     * @param Profile $profile
     * @param Account $account
     * @param array $client Attributes of the client.
     *
     * @return array{0: Client, 1: Contract, 2: Invoice, 3: array{PROTO: int, CORE: int, Billable: int, Overhead: int}}
     */
    protected function createClientWithWorkTypes(Profile $profile, Account $account, array $client = []): array
    {
        [$created, $contract] = $this->createClientWithContract($profile, $client);

        $ids = $this->inProfile($profile, function () use ($profile, $created, $contract) {
            $billable = $created->chargeTypes()->create(['name' => 'Billable', 'profile_id' => $profile->id]);
            $overhead = $created->chargeTypes()->create(['name' => 'Overhead', 'profile_id' => $profile->id]);
            $contract->rates()->create(['effective_from' => '2023-04-13', 'hourly_rate' => '45.00', 'charge_type_id' => $billable->id]);
            $contract->rates()->create(['effective_from' => '2026-11-01', 'hourly_rate' => '50.00', 'charge_type_id' => $billable->id]);
            $contract->rates()->create(['effective_from' => '2026-01-01', 'hourly_rate' => '35.00', 'charge_type_id' => $overhead->id]);

            return [
                'PROTO' => $created->projects()->create(['code' => 'PROTO', 'name' => 'Prototype platform', 'profile_id' => $profile->id])->id,
                'CORE' => $created->projects()->create(['code' => 'CORE', 'name' => 'Core API', 'profile_id' => $profile->id])->id,
                'Billable' => $billable->id,
                'Overhead' => $overhead->id,
            ];
        });

        $invoice = $this->createInvoiceOf($profile, $account, $contract, ['items' => [
            ['project_id' => $ids['PROTO'], 'charge_type_id' => $ids['Billable'], 'quantity' => '80'],
            ['project_id' => $ids['CORE'], 'charge_type_id' => $ids['Overhead'], 'quantity' => '6.5'],
        ]]);

        return [$created, $contract, $invoice, $ids];
    }

    /**
     * Create, in the database, an invoice of the contract through the app's own writer: for October 2026 unless the
     * data say otherwise, frozen unless asked not to.
     *
     * @param Profile $profile
     * @param Account $account
     * @param Contract $contract
     * @param array $data Data of the draft, which replaces the defaults.
     * @param bool $freeze
     *
     * @return Invoice
     */
    protected function createInvoiceOf(Profile $profile, Account $account, Contract $contract, array $data = [], bool $freeze = true): Invoice
    {
        return $this->inProfile($profile, function () use ($profile, $account, $contract, $data, $freeze) {
            $draft = app(InvoiceWriter::class)->create($profile, [
                'client_id' => $contract->client_id,
                'contract_id' => $contract->id,
                'receiving_account_id' => $account->id,
                'period_start' => '2026-10-01',
                'period_end' => '2026-10-31',
                ...$data,
            ]);

            return $freeze ? app(InvoiceFreezer::class)->freeze($profile, $draft) : $draft;
        });
    }

    /**
     * Get a session as the user, through the terminal's integration of their organization, turned on.
     *
     * @param User $user
     * @param bool $writes
     * @param list<int>|null $profileIds
     *
     * @return TerminalSession
     */
    protected function terminalSession(User $user, bool $writes = false, ?array $profileIds = null): TerminalSession
    {
        return new TerminalSession($user, $this->turnTerminalOn($user, $writes, $profileIds));
    }

    /**
     * Get the overview of a ФОП.
     *
     * @param int $id
     * @param string $shortName
     *
     * @return array<string, mixed>
     */
    protected function overviewFixture(int $id = 1, string $shortName = 'Коваленко О. П.'): array
    {
        $statuses = [
            2026 => [4 => ['in_progress', null], 3 => ['overdue', '2026-11-19'], 2 => ['due', '2026-12-19'], 1 => ['paid', null]],
            2025 => [4 => ['paid', null], 3 => ['paid', null], 2 => ['none', null], 1 => ['paid', null]],
        ];
        $years = [];

        foreach ($statuses as $year => $quarters) {
            $rows = [];

            foreach ($quarters as $quarter => [$status, $dueAt]) {
                $income = $year === 2026 ? 1000000 + $quarter * 250000 : 400000 + $quarter * 100000;
                $tax = fn (float $rate) => ['owed' => number_format($income * $rate, 2, '.', ''), 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'due_at' => "$year-11-19", 'state' => 'closed'];
                $rows[] = [
                    'year' => $year,
                    'quarter' => $quarter,
                    'start' => sprintf('%d-%02d-01', $year, $quarter * 3 - 2),
                    'end' => sprintf('%d-%02d-%02d', $year, $quarter * 3, in_array($quarter, [1, 4], true) ? 31 : 30),
                    'is_current' => $year === 2026 && $quarter === 4,
                    'income' => number_format($income, 2, '.', ''),
                    'received' => [['currency' => 'EUR', 'amount' => '1000.00'], ['currency' => 'USD', 'amount' => number_format($income / 41, 2, '.', '')]],
                    'taxes' => [
                        'single_tax' => $status === 'none' ? null : $tax(0.05),
                        'military_levy' => $status === 'none' ? null : $tax(0.01),
                        'social_contribution' => $status === 'none' ? null : ['owed' => '5707.02', 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'due_at' => "$year-10-20", 'state' => 'closed'],
                    ],
                    'status' => $status,
                    'due_at' => $dueAt,
                    'due' => ['declaration' => ($quarter === 4 ? $year + 1 : $year) . '-12-09', 'taxes' => ($quarter === 4 ? $year + 1 : $year) . '-12-19', 'esv' => ($quarter === 4 ? $year + 1 : $year) . '-12-20'],
                ];
            }

            $years[] = [
                'year' => $year,
                'income' => number_format(array_sum(array_column($rows, 'income')), 2, '.', ''),
                'cap' => ['cap' => '10091049.00', 'percent' => $year === 2026 ? '84.2' : '25.0', 'left' => '1591049.00'],
                'taxes' => ['single_tax' => '250000.00', 'military_levy' => '50000.00', 'social_contribution' => '22828.08'],
                'received' => [['currency' => 'EUR', 'amount' => '4000.00']],
                'quarters' => $rows,
            ];
        }

        return [
            'profile' => ['id' => $id, 'full_name' => 'Коваленко Олена Петрівна', 'short_name' => $shortName, 'tax_group' => '3', 'is_active' => true, 'closed_at' => null, 'money_format' => 'space_dot'],
            'today' => '2026-12-05',
            'loaded_at' => '2026-12-05T12:31:00+02:00',
            'current' => ['year' => 2026, 'quarter' => 4],
            'years' => $years,
        ];
    }

    /**
     * Get a quarter of a ФОП, with receipts; with tax lines of every kind and every write allowed, when asked.
     *
     * @param int $year
     * @param int $quarter
     * @param int $receipts
     * @param bool $taxes
     *
     * @return array<string, mixed>
     */
    protected function quarterFixture(int $year = 2026, int $quarter = 3, int $receipts = 3, bool $taxes = false): array
    {
        $reading = ['rate' => '0.0500', 'ytd' => '150000.00', 'previous' => '100000.00', 'quarter' => '50000.00'];

        return [
            'profile' => $this->overviewFixture()['profile'],
            'year' => $year,
            'quarter' => $quarter,
            'start' => sprintf('%d-%02d-01', $year, $quarter * 3 - 2),
            'end' => sprintf('%d-%02d-30', $year, $quarter * 3),
            'is_current' => false,
            'is_ended' => true,
            'today' => '2026-12-05',
            'is_annual' => $quarter === 4,
            'is_tracked' => true,
            'status' => 'overdue',
            'due_at' => '2026-11-19',
            'declaration' => [
                'period_id' => $year * 10 + $quarter,
                'status' => 'none',
                'submitted_at' => null,
                'is_locked' => false,
                'income' => ['ytd' => '3000000.00', 'previous' => '2000000.00', 'quarter' => '1000000.00'],
                'single_tax' => $reading,
                'military_levy' => [...$reading, 'rate' => '0.0100'],
            ],
            'esv' => ['monthly' => '1902.34', 'months' => 3, 'quarter' => '5707.02', 'ytd' => '17121.06'],
            'income_cap' => ['income_cap' => '10091049.00', 'ytd_income' => '3000000.00', 'percent' => '29.7', 'excess' => '0.00', 'excess_rate' => '0.1500', 'excess_tax' => '0.00'],
            'remaining' => [
                'single_tax' => ['owed' => '50000.00', 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'to_pay' => '50000.00'],
                'military_levy' => ['owed' => '10000.00', 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'to_pay' => '10000.00'],
                'social_contribution' => ['owed' => '5707.02', 'paid' => '0.00', 'pending' => '0.00', 'balance' => '0.00', 'to_pay' => '5707.02'],
            ],
            'to_pay' => '65707.02',
            'due' => ['declaration' => '2026-11-09', 'taxes' => '2026-11-19', 'esv' => '2026-10-19'],
            'received' => [['currency' => 'USD', 'amount' => '24000.00']],
            'receipts' => array_map(fn (int $index) => [
                'kind' => 'receipt',
                'date' => sprintf('%d-%02d-%02d', $year, $quarter * 3 - 2, $index + 1),
                'amount' => '8000.00',
                'currency' => 'USD',
                'nbu_rate' => '41.6667',
                'uah_amount' => '333333.33',
                'client' => "Клієнт з дуже довгою назвою, якої не вміщує вузьке вікно № $index",
                'invoice_number' => "INV-$index",
                'description' => null,
            ], range(1, $receipts)),
            'taxes' => $taxes ? $this->taxLinesFixture($year, $quarter) : [],
            ...($taxes ? ['can' => ['pay' => true, 'confirm' => true, 'undo' => true, 'file' => true]] : []),
        ];
    }

    /**
     * Get a quarter's tax lines of every kind, as `QuarterData` gives them (the tax ledger's items, unpaid first): ЄСВ's
     * month and a receipt's ЄП and ВЗ unpaid (overdue), a receipt's ЄП without a client unpaid, a failed payment with
     * and without its date, a sent ВЗ and a sent ЄСВ, a paid ЄП of a large amount, a paid ЄСВ, and a paid ЄП allocated to
     * the whole quarter.
     *
     * @param int $year
     * @param int $quarter
     *
     * @return list<array<string, mixed>>
     */
    protected function taxLinesFixture(int $year = 2026, int $quarter = 3): array
    {
        $month = $quarter * 3 - 2;
        $receipt = fn (int $id, int $day, ?string $client) => [
            'id' => $id,
            'invoice_id' => $id,
            'invoice_number' => "INV-$id",
            'invoice_source' => 'generated',
            'client_name' => $client,
            'description' => null,
            'received_at' => sprintf('%d-%02d-%02d', $year, $month, $day),
        ];
        $long = 'Клієнт з дуже довгою назвою, якої не вміщує вузьке вікно № 1';
        $line = fn (string $kind, string $tax, string $amount, string $status, ?int $payment, ?array $of, ?int $periodMonth, ?string $paidAt) => [
            'kind' => $kind,
            'tax_type' => $tax,
            'amount' => $amount,
            'status' => $status,
            'tax_payment_id' => $payment,
            'receipt' => $of,
            'period_month' => $periodMonth,
            'paid_at' => $paidAt,
            'account' => $payment === null ? null : ['id' => 3, 'name' => 'ПриватБанк ФОП', 'currency' => 'UAH'],
            'quarter' => ['year' => $year, 'quarter' => $quarter],
            'month' => sprintf('%d-%02d', $year, $month),
            'due_at' => $tax === 'social_contribution' ? '2026-10-19' : '2026-11-19',
        ];

        return [
            $line('obligation', 'social_contribution', '1902.34', 'unpaid', null, null, $month + 1, null),
            $line('obligation', 'single_tax', '16666.67', 'unpaid', null, $receipt(1, 2, $long), null, null),
            $line('obligation', 'military_levy', '3333.33', 'unpaid', null, $receipt(1, 2, $long), null, null),
            $line('obligation', 'single_tax', '123456.78', 'unpaid', null, $receipt(2, 3, null), null, null),
            $line('payment', 'military_levy', '3333.33', 'failed', 11, $receipt(3, 4, 'Nordwave GmbH'), null, '2026-11-02'),
            $line('payment', 'single_tax', '16666.67', 'failed', 12, $receipt(3, 4, 'Nordwave GmbH'), null, null),
            $line('payment', 'military_levy', '3333.33', 'sent', 13, $receipt(4, 5, 'Kestrel Studio'), null, '2026-11-18'),
            $line('payment', 'social_contribution', '1902.34', 'sent', 14, null, $month + 2, '2026-11-18'),
            $line('payment', 'single_tax', '123456.78', 'paid', 15, $receipt(5, 6, $long), null, '2026-11-12'),
            $line('payment', 'social_contribution', '1902.34', 'paid', 16, null, $month, '2026-10-12'),
            $line('payment', 'single_tax', '5000.00', 'paid', 17, null, null, '2026-11-19'),
        ];
    }

    /**
     * Get the invoices of a ФОП: fourteen over 2026 and 2025, newest first, of every status, or none.
     *
     * @param bool $empty
     *
     * @return array<string, mixed>
     */
    protected function invoicesFixture(bool $empty = false): array
    {
        $clients = [
            'Brightline Labs LLC',
            'Товариство з обмеженою відповідальністю «Дуже довга назва клієнта, яка не вміщується»',
            'Nordwave GmbH',
            'Kestrel Studio',
        ];
        $rows = [
            // [number, status, issued, due, total, currency, received, client, source]
            [null, 'draft', '2026-11-30', '2026-12-14', '3460.50', 'USD', '0.00', 0, 'generated'],
            ['KS-2026-10-15-7', 'ready', '2026-10-15', '2026-10-19', '640.00', 'USD', '0.00', 3, 'generated'],
            ['OA-2026-10-15-11', 'sent', '2026-10-15', '2026-12-25', '2150.00', 'USD', '0.00', 2, 'generated'],
            ['LS-2026-10-15-11', 'sent', '2026-10-15', '2026-10-29', '17600.00', 'EUR', '7600.00', 1, 'generated'],
            ['BL-2026-10-14-13', 'paid', '2026-10-14', '2026-10-28', '3892.50', 'USD', '3892.50', 0, 'generated'],
            ['BL-2026-09-30-12', 'paid', '2026-09-30', '2026-10-14', '3892.50', 'USD', '3892.50', 0, 'generated'],
            ['NW-2026-031', 'paid', '2026-08-31', null, '340.00', 'EUR', '340.00', 2, 'external'],
            ['KS-2026-08-15-6', 'cancelled', '2026-08-15', '2026-08-19', '420.00', 'USD', '0.00', 3, 'generated'],
            [null, 'draft', '2026-08-01', null, '1000.00', 'EUR', '0.00', 2, 'external'],
            ['BL-2026-07-31-10', 'paid', '2026-07-31', '2026-08-14', '3806.00', 'USD', '3806.00', 0, 'generated'],
            ['BL-2025-12-31-9', 'paid', '2025-12-31', '2026-01-14', '123456.78', 'USD', '123456.78', 0, 'generated'],
            ['LS-2025-11-30-8', 'sent', '2025-11-30', '2025-12-14', '18100.00', 'EUR', '0.00', 1, 'generated'],
            ['NW-2025-10-31-3', 'paid', '2025-10-31', '2025-11-30', '1200.00', 'EUR', '1200.00', 2, 'generated'],
            ['KS-2025-09-15-5', 'cancelled', '2025-09-15', '2025-09-19', '420.00', 'USD', '0.00', 3, 'generated'],
        ];
        $invoices = [];

        foreach ($empty ? [] : $rows as $index => [$number, $status, $issued, $due, $total, $currency, $received, $client, $source]) {
            $isOpen = in_array($status, ['ready', 'sent'], true);
            $left = number_format((float) $total - (float) $received, 2, '.', '');
            $start = substr($issued, 0, 8) . '01';
            $invoices[] = [
                'id' => 100 - $index,
                'number' => $number ?? ($source === 'generated' ? 'BL-2026-11-30-14' : null),
                'is_preview' => $number === null && $source === 'generated',
                'source' => $source,
                'status' => $status,
                'client' => ['id' => $client + 1, 'name' => $clients[$client]],
                'contract' => ['id' => $client + 1, 'name' => 'Service Agreement dated April 13, 2023'],
                'period_start' => $index === 1 ? '2026-09-16' : $start,
                'period_end' => $index === 1 ? '2026-10-15' : $issued,
                'issued_at' => $issued,
                'due_at' => $due,
                'currency' => $currency,
                'subtotal' => $total,
                'adjustment_amount' => '0.00',
                'adjustment_label' => null,
                'total' => $total,
                'received' => $received,
                'outstanding' => $isOpen ? $left : null,
                'overdue_since' => $isOpen && $due !== null && $due < '2026-12-05' && (float) $left > 0 ? $due : null,
                'items' => [
                    ['description' => 'IT services in accordance with the Service Agreement dated April 13, 2023, for the month', 'quantity' => '86.50', 'unit' => 'hour', 'unit_price' => '45.00', 'amount' => '3892.50'],
                    ['description' => 'Licence of the software', 'quantity' => '1.00', 'unit' => 'fixed', 'unit_price' => '100.00', 'amount' => '100.00'],
                    ['description' => 'Cloud servers', 'quantity' => '3.00', 'unit' => 'item', 'unit_price' => '12.50', 'amount' => '37.50'],
                ],
                // A draft has no file (InvoicesData)
                'file_name' => $status === 'draft' || ($source === 'external' && $number === null) ? null : 'Kovalenko_Olena_Invoice_' . str_replace('-', '_', substr($issued, 0, 7)) . '_' . $number . '.pdf',
                'has_file' => $status !== 'draft',
            ];
        }

        $years = [];

        foreach ($invoices as $invoice) {
            $year = (int) substr($invoice['issued_at'], 0, 4);
            $last = array_key_last($years);

            if ($last === null || $years[$last]['year'] !== $year) {
                $years[] = ['year' => $year, 'invoices' => []];
                $last = array_key_last($years);
            }

            $years[$last]['invoices'][] = $invoice;
        }

        $count = fn (array $statuses) => count(array_filter($invoices, fn (array $invoice) => in_array($invoice['status'], $statuses, true)));

        return [
            'profile' => $this->overviewFixture()['profile'],
            'today' => '2026-12-05',
            'loaded_at' => '2026-12-05T12:31:00+02:00',
            'counts' => ['all' => count($invoices), 'unpaid' => $count(['ready', 'sent']), 'drafts' => $count(['draft'])],
            'years' => $years,
        ];
    }

    /**
     * Get an invoice of the fixed list, as `InvoiceData` gives it, with receipts (and a refund).
     *
     * @param int $id
     * @param int $receipts
     *
     * @return array<string, mixed>
     */
    protected function invoiceFixture(int $id = 97, int $receipts = 3): array
    {
        $list = $this->invoicesFixture();
        $invoice = collect($list['years'])->flatMap(fn (array $year) => $year['invoices'])->firstWhere('id', $id) ?? $list['years'][0]['invoices'][0];
        $rows = array_map(fn (int $index) => [
            'kind' => $index === $receipts ? 'refund' : 'receipt',
            'date' => sprintf('2026-11-%02d', $index + 1),
            'amount' => '2500.00',
            'currency' => $invoice['currency'],
            'nbu_rate' => '48.1234',
            'uah_amount' => '120308.50',
        ], range(1, $receipts));

        return [
            'profile' => $list['profile'],
            'today' => $list['today'],
            'loaded_at' => $list['loaded_at'],
            ...$invoice,
            'sent_at' => in_array($invoice['status'], ['sent', 'paid'], true) ? $invoice['issued_at'] : null,
            'paid_at' => $invoice['status'] === 'paid' ? $invoice['due_at'] : null,
            'cancelled_at' => $invoice['status'] === 'cancelled' ? $invoice['issued_at'] : null,
            'account' => ['id' => 1, 'name' => 'Wise EUR · рахунок для надходжень від клієнтів'],
            'receipts' => $rows,
            'can_unfreeze' => false,
            'actions' => ['send', 'receipt', 'pdf', 'cancel'],
        ];
    }

    /**
     * Get a source of the fixtures, which counts its reads.
     *
     * @param int $profiles The number of ФОП, the last one closed when there are several.
     *
     * @return TerminalSource&object{reads: list<string>}
     */
    protected function sourceFixture(int $profiles = 1): TerminalSource
    {
        $test = $this;

        return new class($test, $profiles) implements TerminalSource
        {
            /**
             * The reads, such as `overview:1`, `quarter:1:2026:3`, `invoices:1` and `invoice:1:97`.
             *
             * @var list<string>
             */
            public array $reads = [];

            public function __construct(protected object $test, protected int $count) {}

            public function profiles(): array
            {
                return array_map(fn (int $id) => [
                    'id' => $id,
                    'full_name' => "ФОП номер $id",
                    'short_name' => "ФОП $id",
                    'is_active' => $id === 1 || $id < $this->count,
                ], range(1, $this->count));
            }

            public function overview(int $profile): array
            {
                $this->reads[] = "overview:$profile";

                return (fn () => $this->overviewFixture($profile, "ФОП $profile"))->call($this->test);
            }

            public function quarter(int $profile, int $year, int $quarter): array
            {
                $this->reads[] = "quarter:$profile:$year:$quarter";

                return (fn () => $this->quarterFixture($year, $quarter))->call($this->test);
            }

            public function invoices(int $profile): array
            {
                $this->reads[] = "invoices:$profile";

                return (fn () => $this->invoicesFixture())->call($this->test);
            }

            public function invoice(int $profile, int $invoice): array
            {
                $this->reads[] = "invoice:$profile:$invoice";

                return (fn () => $this->invoiceFixture($invoice))->call($this->test);
            }
        };
    }

    /**
     * Get a source of the fixtures, which writes: changes allowed, each write recorded (`writes`, such as
     * `POST profiles/1/invoices/97/freeze`) and answered with the answer given (a 200 by default); the overview with
     * receipts allowed (`can_receive`), and an invoice's PDF read as a file (`pdfs`, such as `pdf:1:97`).
     *
     * @param int $profiles
     * @param ApiAnswer|null $answer
     *
     * @return TerminalSource&TerminalWriter&TerminalFileSource&object{reads: list<string>, writes: list<string>, pdfs: list<string>}
     */
    protected function writingSourceFixture(int $profiles = 1, ?ApiAnswer $answer = null): TerminalSource&TerminalWriter&TerminalFileSource
    {
        return new class($this->sourceFixture($profiles), $answer ?? new ApiAnswer(200, ['data' => []])) implements TerminalFileSource, TerminalSource, TerminalWriter
        {
            /**
             * The PDFs read, such as `pdf:1:97`.
             *
             * @var list<string>
             */
            public array $pdfs = [];

            /**
             * The writes, such as `POST profiles/1/invoices/97/freeze {"sent_at":"2026-12-05"}`.
             *
             * @var list<string>
             */
            public array $writes = [];

            /**
             * The reads of the fixed source.
             *
             * @var list<string>
             */
            public array $reads = [];

            public function __construct(protected TerminalSource $source, protected ApiAnswer $answer) {}

            public function profiles(): array
            {
                return $this->source->profiles();
            }

            public function overview(int $profile): array
            {
                $this->reads[] = "overview:$profile";

                return [...$this->source->overview($profile), 'can_receive' => true];
            }

            public function quarter(int $profile, int $year, int $quarter): array
            {
                $this->reads[] = "quarter:$profile:$year:$quarter";

                return $this->source->quarter($profile, $year, $quarter);
            }

            public function invoices(int $profile): array
            {
                $this->reads[] = "invoices:$profile";

                return [...$this->source->invoices($profile), 'can_create' => true];
            }

            public function invoice(int $profile, int $invoice): array
            {
                $this->reads[] = "invoice:$profile:$invoice";

                return [...$this->source->invoice($profile, $invoice), 'actions' => ['freeze', 'unfreeze', 'send', 'cancel', 'delete']];
            }

            public function allowsWrites(): bool
            {
                return true;
            }

            public function write(string $method, string $path, ?array $body = null): ApiAnswer
            {
                $this->writes[] = trim("$method $path " . ($body === null ? '' : json_encode($body)));

                return $this->answer;
            }

            public function newInvoice(int $profile): NewInvoice
            {
                throw new TerminalException('No new invoice in the fixtures.');
            }

            public function newReceipt(int $profile): NewReceipt
            {
                throw new TerminalException('No new receipt in the fixtures.');
            }

            public function taxes(int $profile): QuarterTaxes
            {
                throw new TerminalException('No taxes paid in the fixtures.');
            }

            public function invoicePdf(int $profile, int $invoice): ApiAnswer
            {
                $this->pdfs[] = "pdf:$profile:$invoice";

                return new ApiAnswer(200, file: ['name' => "Invoice $invoice.pdf", 'type' => 'application/pdf', 'bytes' => '%PDF-1.4']);
            }
        };
    }
}
