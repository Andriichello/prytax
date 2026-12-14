<?php

namespace PryTax\Console\Terminal;

use Carbon\CarbonImmutable;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Auth;
use PryTax\Enums\InvoiceStatus;
use PryTax\Helpers\Decimal;
use PryTax\Http\Resources\PaymentResource;
use PryTax\Models\Invoice;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\Refund;
use PryTax\Repositories\InvoiceRepository;

/**
 * Class InvoiceData.
 *
 * The terminal's invoice of a ФОП: what the list says of it (`InvoicesData::invoiceOf`: its number, client, contract,
 * period, dates, totals, what is received and left, since when it is overdue, its items, its file name), with its
 * dates of sending, payment and cancellation, the account it is paid to, the receipts against it (and their refunds)
 * oldest first, and the actions its status allows the user, as the API's policy answers them (`freeze`, `unfreeze`
 * while it has no receipts, `send`, `cancel`, `delete` a draft, `pdf` once frozen, `receipt` while something is left
 * to pay), which the screen's keys will follow. It is read as `GET profiles/{profile}/invoices/{id}` reads it, through
 * `InvoiceRepository::builder()` and the resources. Run it inside `TerminalSession::read()`.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Console\Terminal
 */
class InvoiceData
{
    /**
     * The actions of an invoice, in the order the screen lists them.
     *
     * @var list<string>
     */
    public const array ACTIONS = ['freeze', 'unfreeze', 'send', 'receipt', 'pdf', 'cancel', 'delete'];

    /**
     * InvoiceData constructor.
     *
     * @param InvoiceRepository $repository
     * @param InvoicesData $list
     */
    public function __construct(protected InvoiceRepository $repository, protected InvoicesData $list) {}

    /**
     * Get the invoice of the ФОП, the current one.
     *
     * @param Profile $profile
     * @param int $id
     * @param CarbonImmutable|null $today
     *
     * @return array<string, mixed> As `InvoicesData::invoiceOf`, and `profile`, `today`, `loaded_at`, `sent_at`,
     *                              `paid_at`, `cancelled_at`, `account` (array{id: int, name: string}|null), `receipts`
     *                              (list<array{kind: string, date: string, amount: string, currency: string, nbu_rate: string, uah_amount: string}>),
     *                              `can_unfreeze` and `actions` (list<string>).
     * @throws TerminalException When the ФОП has no such invoice, which the user may see.
     */
    public function make(Profile $profile, int $id, ?CarbonImmutable $today = null): array
    {
        $today = ($today ?? CarbonImmutable::now())->startOfDay();
        $request = InvoicesData::request(['filter' => ['status' => ['in' => implode(',', InvoicesData::FILTERS['all'])]]]);

        /** @var Invoice|null $invoice */
        $invoice = $this->repository->builder($request)
            ->with(['client', 'contract', 'items', 'primaryFile', 'profile', 'receivingAccount', 'payments.refunds'])
            ->find($id);

        if ($invoice === null) {
            throw new TerminalException(trans('terminal.errors.no_invoice', ['invoice' => $id]));
        }

        $data = $this->list->invoiceOf($invoice, $request, $today);
        $canUnfreeze = (bool) $invoice->can_unfreeze;

        return [
            'profile' => OverviewData::profileOf($profile),
            'today' => $today->toDateString(),
            'loaded_at' => CarbonImmutable::now()->toIso8601String(),
            ...$data,
            'sent_at' => $invoice->sent_at?->toDateString(),
            'paid_at' => $invoice->paid_at?->toDateString(),
            'cancelled_at' => $invoice->cancelled_at?->toDateString(),
            'account' => $invoice->receivingAccount === null ? null : ['id' => (int) $invoice->receivingAccount->id, 'name' => (string) $invoice->receivingAccount->name],
            'receipts' => $this->receiptsOf($invoice, $request),
            'can_unfreeze' => $canUnfreeze,
            'actions' => $this->actionsOf($invoice, $data, $canUnfreeze),
        ];
    }

    /**
     * Get the receipts against the invoice and their refunds, oldest first (a refund after its receipt on a day).
     *
     * @param Invoice $invoice
     * @param Request $request
     *
     * @return list<array{kind: string, date: string, amount: string, currency: string, nbu_rate: string, uah_amount: string}>
     */
    protected function receiptsOf(Invoice $invoice, Request $request): array
    {
        $rows = [];

        foreach ($invoice->payments as $payment) {
            /** @var Payment $payment */
            $receipt = (new PaymentResource($payment))->toArray($request);
            $rows[] = [
                'kind' => 'receipt',
                'date' => (string) $receipt['received_at'],
                'amount' => (string) $receipt['amount'],
                'currency' => (string) $receipt['currency'],
                'nbu_rate' => (string) $receipt['nbu_rate'],
                'uah_amount' => (string) $receipt['uah_amount'],
            ];

            foreach ($payment->refunds as $refund) {
                /** @var Refund $refund */
                $rows[] = [
                    'kind' => 'refund',
                    'date' => $refund->refunded_at->toDateString(),
                    'amount' => Decimal::money($refund->amount),
                    'currency' => (string) $refund->currency,
                    'nbu_rate' => (string) $refund->nbu_rate,
                    'uah_amount' => Decimal::money($refund->uah_amount),
                ];
            }
        }

        usort($rows, fn (array $first, array $second) => $first['date'] <=> $second['date']);

        return $rows;
    }

    /**
     * Get the actions the invoice's status allows the user, as the API's policy answers them.
     *
     * @param Invoice $invoice
     * @param array<string, mixed> $data
     * @param bool $canUnfreeze
     *
     * @return list<string>
     */
    protected function actionsOf(Invoice $invoice, array $data, bool $canUnfreeze): array
    {
        $user = Auth::user();

        if ($user === null) {
            return [];
        }

        $allowed = [
            'freeze' => $user->can('freeze', $invoice),
            'unfreeze' => $canUnfreeze && $user->can('unfreeze', $invoice),
            'send' => $user->can('send', $invoice),
            'receipt' => $data['outstanding'] !== null && Decimal::of($data['outstanding'])->isPositive() && $user->can('create', Payment::class),
            // A frozen invoice's document: its file, or the generated PDF, which the API renders again when missing
            'pdf' => $invoice->status !== InvoiceStatus::Draft && ($invoice->primary_file_id !== null || ($invoice->isGenerated() && $invoice->snapshot !== null)) && $user->can('view', $invoice),
            'cancel' => $user->can('cancel', $invoice),
            'delete' => $user->can('delete', $invoice),
        ];

        return array_values(array_filter(self::ACTIONS, fn (string $action) => $allowed[$action]));
    }
}
