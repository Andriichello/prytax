<?php

namespace PryTax\Console\Terminal;

use BackedEnum;
use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use PryTax\Enums\InvoiceSource;
use PryTax\Enums\InvoiceStatus;
use PryTax\Helpers\Decimal;
use PryTax\Http\Resources\InvoiceItemResource;
use PryTax\Http\Resources\InvoiceResource;
use PryTax\Models\Invoice;
use PryTax\Models\InvoiceItem;
use PryTax\Models\Profile;
use PryTax\Repositories\InvoiceRepository;
use PryTax\Services\Invoices\InvoiceFileNamer;

/**
 * Class InvoicesData.
 *
 * The terminal's list of a ФОП's invoices: the documents (generated and uploaded, not the virtual records of payments
 * without an invoice), newest issued first, by the year of issue, each with its number (a draft's preview, as Інвойси
 * shows it), client, period, dates, total and currency, status, what its receipts cover (`paid_amount`), what is left
 * to pay while it is open, since when it is overdue (its due date, as the overview names a missed deadline), its items
 * and its PDF's file name; how many invoices each of the list's filters (`all`, `unpaid`, `drafts`) holds; and whether
 * the user may create one (the API's policy). The invoices are the API's own: `InvoiceRepository::builder()`
 * (the user's `index`, the `period` and `status` filters, the default sort, `paid_amount`) and `InvoiceResource`, as
 * `GET profiles/{profile}/invoices` and Claude's `list-invoices` read them; overdue is Інвойси's rule (ready or sent,
 * its due date past, less received than its total). Run it inside `TerminalSession::read()`.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class InvoicesData
{
    /**
     * The list's filters, each with the statuses it shows, in the order `tab` cycles them.
     *
     * @var array<string, list<string>>
     */
    public const array FILTERS = [
        'all' => ['draft', 'ready', 'sent', 'paid', 'cancelled'],
        'unpaid' => ['ready', 'sent'],
        'drafts' => ['draft'],
    ];

    /**
     * InvoicesData constructor.
     *
     * @param InvoiceRepository $repository
     * @param InvoiceFileNamer $fileNames
     */
    public function __construct(protected InvoiceRepository $repository, protected InvoiceFileNamer $fileNames) {}

    /**
     * Get the ФОП's invoices, the current one: those of the statuses (all by default) issued in the year (any by
     * default); the counts are of every status of the year.
     *
     * @param Profile $profile
     * @param list<string>|null $statuses
     * @param int|null $year
     * @param CarbonImmutable|null $today
     *
     * @return array{
     *     profile: array{id: int, full_name: string, short_name: string, tax_group: string, is_active: bool, closed_at: string|null, money_format: string},
     *     today: string,
     *     loaded_at: string,
     *     counts: array{all: int, unpaid: int, drafts: int},
     *     can_create: bool,
     *     years: list<array{year: int, invoices: list<array<string, mixed>>}>,
     * }
     */
    public function make(Profile $profile, ?array $statuses = null, ?int $year = null, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        $request = self::request(['filter' => array_filter([
            'status' => ['in' => implode(',', self::FILTERS['all'])],
            'period' => $year === null ? null : ['in' => (string) $year],
        ])]);
        $invoices = $this->repository->builder($request)
            ->with(['client', 'contract', 'items', 'primaryFile', 'profile'])
            ->get()
            ->map(fn (Invoice $invoice) => $this->invoiceOf($invoice, $request, $today))
            ->all();

        $counts = [];

        foreach (self::FILTERS as $filter => $shown) {
            $counts[$filter] = count(array_filter($invoices, fn (array $invoice) => in_array($invoice['status'], $shown, true)));
        }

        $years = [];

        foreach ($invoices as $invoice) {
            if ($statuses !== null && !in_array($invoice['status'], $statuses, true)) {
                continue;
            }

            $issued = (int) substr($invoice['issued_at'], 0, 4);
            $last = array_key_last($years);

            if ($last === null || $years[$last]['year'] !== $issued) {
                $years[] = ['year' => $issued, 'invoices' => []];
                $last = array_key_last($years);
            }

            $years[$last]['invoices'][] = $invoice;
        }

        return [
            'profile' => OverviewData::profileOf($profile),
            'today' => $today->toDateString(),
            'loaded_at' => CarbonImmutable::now()->toIso8601String(),
            'counts' => $counts,
            'can_create' => (bool) Auth::user()?->can('create', Invoice::class),
            'years' => $years,
        ];
    }

    /**
     * Get the invoices of the list, newest first, which the filter shows.
     *
     * @param array{years: list<array{invoices: list<array<string, mixed>>}>} $data
     * @param string $filter
     *
     * @return list<array<string, mixed>>
     */
    public static function shown(array $data, string $filter): array
    {
        $statuses = self::FILTERS[$filter] ?? self::FILTERS['all'];
        $invoices = array_merge(...array_map(fn (array $year) => $year['invoices'], $data['years'] ?: [['invoices' => []]]));

        return array_values(array_filter($invoices, fn (array $invoice) => in_array($invoice['status'], $statuses, true)));
    }

    /**
     * Find the invoice of the list, which the words name: by its id (digits), or by its number in any case; of any
     * status. As `--open=invoice:…` and `prytax:invoice:pdf` name one.
     *
     * @param array{years: list<array{invoices: list<array<string, mixed>>}>} $data
     * @param string $named
     *
     * @return array<string, mixed>|null
     */
    public static function find(array $data, string $named): ?array
    {
        $named = trim($named);

        return array_find(self::shown($data, 'all'), fn (array $invoice) => (ctype_digit($named) && $invoice['id'] === (int) $named)
            || ($named !== '' && mb_strtolower((string) $invoice['number']) === mb_strtolower($named)));
    }

    /**
     * Describe an invoice for the list: the resource's figures, the number Інвойси shows, what is left and since when
     * it is overdue, its items and its file name.
     *
     * @param Invoice $invoice With `paid_amount`, its client, contract, items, primary file and ФОП.
     * @param Request $request
     * @param CarbonImmutable $today
     *
     * @return array{
     *     id: int,
     *     number: string|null,
     *     is_preview: bool,
     *     source: string,
     *     status: string,
     *     client: array{id: int, name: string},
     *     contract: array{id: int, name: string}|null,
     *     period_start: string,
     *     period_end: string,
     *     issued_at: string,
     *     due_at: string|null,
     *     currency: string,
     *     subtotal: string,
     *     adjustment_amount: string,
     *     adjustment_label: string|null,
     *     total: string,
     *     received: string,
     *     outstanding: string|null,
     *     overdue_since: string|null,
     *     items: list<array{description: string, quantity: string, unit: string, unit_price: string, amount: string}>,
     *     file_name: string|null,
     *     has_file: bool,
     * }
     */
    public function invoiceOf(Invoice $invoice, Request $request, CarbonImmutable $today): array
    {
        $resource = (new InvoiceResource($invoice))->toArray($request);
        [$number, $isPreview] = self::numberOf($invoice);
        $isOpen = in_array($invoice->status, [InvoiceStatus::Ready, InvoiceStatus::Sent], true);
        $left = Decimal::max(Decimal::of($resource['total'])->minus(Decimal::of($resource['paid_amount'])), 0);
        $dueAt = $resource['due_at'] === null ? null : CarbonImmutable::parse($resource['due_at']);
        $isOverdue = $isOpen && $dueAt !== null && $dueAt->lt($today) && $left->isPositive();

        return [
            'id' => (int) $resource['id'],
            'number' => $number,
            'is_preview' => $isPreview,
            'source' => $invoice->source->value,
            'status' => $invoice->status->value,
            'client' => ['id' => (int) $invoice->client_id, 'name' => (string) $invoice->client?->name],
            'contract' => $invoice->contract === null ? null : ['id' => (int) $invoice->contract->id, 'name' => (string) $invoice->contract->name],
            'period_start' => $resource['period_start'],
            'period_end' => $resource['period_end'],
            'issued_at' => $resource['issued_at'],
            'due_at' => $resource['due_at'],
            'currency' => $resource['currency'],
            'subtotal' => $resource['subtotal'],
            'adjustment_amount' => $resource['adjustment_amount'],
            'adjustment_label' => $resource['adjustment_label'],
            'total' => $resource['total'],
            'received' => $resource['paid_amount'],
            'outstanding' => $isOpen ? Decimal::money($left) : null,
            // Overdue since its due date, written as the overview writes a missed deadline («прострочено з 19.11.2026»)
            'overdue_since' => $isOverdue ? $dueAt->toDateString() : null,
            'items' => $invoice->items->map(fn (InvoiceItem $item) => self::itemOf((new InvoiceItemResource($item))->toArray($request)))->values()->all(),
            // A draft has no file (an unfrozen one's old document isn't its own any more)
            'file_name' => $invoice->status === InvoiceStatus::Draft ? null : $this->fileNameOf($invoice),
            'has_file' => $invoice->primary_file_id !== null,
        ];
    }

    /**
     * Get the number an invoice's row shows, as Інвойси does (`invoiceRowNumber`), and whether it's a draft's preview:
     * past the draft its number; an uploaded draft's own; a number typed by hand on a draft; else the number its
     * freeze would give.
     *
     * @param Invoice $invoice
     *
     * @return array{0: string|null, 1: bool}
     */
    public static function numberOf(Invoice $invoice): array
    {
        if ($invoice->status !== InvoiceStatus::Draft || $invoice->source === InvoiceSource::External) {
            return [$invoice->number, false];
        }

        if ($invoice->number !== null && $invoice->sequence_number === null) {
            return [$invoice->number, false];
        }

        return [$invoice->number_preview ?? $invoice->number, true];
    }

    /**
     * Get the file name of the invoice's PDF: its document's, once it has one; else the one its freeze gave a generated
     * invoice (`InvoiceFileNamer`, the contract's template); null for an uploaded one without its file. A draft's is
     * null in the data (`invoiceOf()`): it has no file.
     *
     * @param Invoice $invoice
     *
     * @return string|null
     */
    public function fileNameOf(Invoice $invoice): ?string
    {
        if ($invoice->primaryFile !== null) {
            return (string) $invoice->primaryFile->name;
        }

        return $invoice->isGenerated() ? $this->fileNames->forInvoice($invoice) : null;
    }

    /**
     * Describe an item, from its resource.
     *
     * @param array<string, mixed> $item
     *
     * @return array{description: string, quantity: string, unit: string, unit_price: string, amount: string}
     */
    public static function itemOf(array $item): array
    {
        $unit = $item['unit'];

        return [
            'description' => (string) $item['description'],
            'quantity' => (string) $item['quantity'],
            'unit' => $unit instanceof BackedEnum ? (string) $unit->value : (string) $unit,
            'unit_price' => (string) $item['unit_price'],
            'amount' => (string) $item['amount'],
        ];
    }

    /**
     * Get a request of the API, as the user reading (inside `TerminalSession::read()`), with the query.
     *
     * @param array<string, mixed> $query
     *
     * @return Request
     */
    public static function request(array $query = []): Request
    {
        $request = Request::create('/', 'GET', $query);
        $user = Auth::user();
        $request->setUserResolver(fn () => $user);

        return $request;
    }
}
