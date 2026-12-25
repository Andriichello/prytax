<?php

namespace PryTax\Services\Taxes;

use Brick\Math\BigDecimal;
use Carbon\CarbonImmutable;
use Illuminate\Support\Arr;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;
use PryTax\Enums\TaxAllocation;
use PryTax\Enums\TaxPaymentStatus;
use PryTax\Enums\TaxType;
use PryTax\Helpers\Decimal;
use PryTax\Models\Account;
use PryTax\Models\Payment;
use PryTax\Models\Profile;
use PryTax\Models\TaxPayment;
use PryTax\Services\Alerts\AlertSync;

/**
 * Class TaxPaymentRecorder.
 *
 * Records payments of taxes (design.md §8.4) in one of three allocations: to a receipt, whose quarter and month it
 * takes, and what is left of whose ЄП or ВЗ it pays when no amount is given; to a month, whose quarter it computes; or
 * to a quarter, whose ЄП above the income cap it pays (and imported history). The period columns are always filled. ЄСВ
 * isn't a tax of a receipt, so it is allocated to months or quarters only. A receipt's tax is paid once, and topped up
 * only when the receipt was corrected since: a payment is refused, once nothing is left to pay. A payment from a
 * foreign-currency account keeps what left it, which the bank sold at its own rate.
 *
 * @author Andrii Prykhodko <andriichello@gmail.com>
 * @package PryTax\Services\Taxes
 */
class TaxPaymentRecorder
{
    /**
     * TaxPaymentRecorder constructor.
     *
     * @param AlertSync $alerts
     * @param TaxLiabilityCalculator $calculator
     */
    public function __construct(
        protected AlertSync $alerts,
        protected TaxLiabilityCalculator $calculator
    ) {}

    /**
     * Record a tax payment of the validated data.
     *
     * @param Profile $profile
     * @param array $data
     *
     * @return TaxPayment
     * @throws ValidationException
     */
    public function record(Profile $profile, array $data): TaxPayment
    {
        $payment = new TaxPayment;
        $payment->profile_id = $profile->getKey();

        return $this->save($profile, $payment, $data);
    }

    /**
     * Update the tax payment with the validated data.
     *
     * @param Profile $profile
     * @param TaxPayment $payment
     * @param array $data
     *
     * @return TaxPayment
     * @throws ValidationException
     */
    public function update(Profile $profile, TaxPayment $payment, array $data): TaxPayment
    {
        return $this->save($profile, $payment, [...$payment->only([
            'tax_type', 'allocation', 'payment_id', 'period_year', 'period_quarter', 'period_month', 'status',
            'paid_from_account_id', 'original_amount',
        ]), 'paid_at' => $payment->paid_at?->toDateString(), ...$data]);
    }

    /**
     * Delete the tax payment.
     *
     * @param Profile $profile
     * @param TaxPayment $payment
     *
     * @return void
     */
    public function delete(Profile $profile, TaxPayment $payment): void
    {
        DB::transaction(fn () => $payment->delete());

        $this->alerts->syncAfterCommit($profile);
    }

    /**
     * Move the tax payments of the receipt to its quarter and month, after its date changed: they pay its tax, which
     * is owed there now.
     *
     * @param Payment $receipt
     *
     * @return void
     */
    public function followReceipt(Payment $receipt): void
    {
        foreach ($receipt->taxPayments()->get() as $payment) {
            $payment->fill([
                'period_year' => $receipt->received_at->year,
                'period_quarter' => $receipt->received_at->quarter,
                'period_month' => $receipt->received_at->month,
            ])->save();
        }
    }

    /**
     * Fill the tax payment with the data, with its period derived from the allocation, and save it.
     *
     * @param Profile $profile
     * @param TaxPayment $payment
     * @param array $data
     *
     * @return TaxPayment
     * @throws ValidationException
     */
    protected function save(Profile $profile, TaxPayment $payment, array $data): TaxPayment
    {
        $type = $data['tax_type'] instanceof TaxType ? $data['tax_type'] : TaxType::from($data['tax_type']);
        $allocation = $data['allocation'] instanceof TaxAllocation
            ? $data['allocation']
            : TaxAllocation::from($data['allocation']);

        $data = [...$data, ...$this->period($type, $allocation, $data)];
        $data = [...$data, ...$this->original($data)];
        $this->assertDate($data);

        DB::transaction(function () use ($profile, $payment, $data) {
            $payment->fill(Arr::only($data, $payment->getFillable()));
            $this->takeWhatIsLeft($profile, $payment, !empty($data['amount']));

            $payment->save();
        });

        $this->alerts->syncAfterCommit($profile);

        return $payment;
    }

    /**
     * Make sure a sent or paid tax payment has its date, which the account's balance takes it on, and that a paid
     * one isn't dated in the future.
     *
     * @param array $data
     *
     * @return void
     * @throws ValidationException
     */
    protected function assertDate(array $data): void
    {
        $status = $data['status'] ?? TaxPaymentStatus::Sent;
        $status = $status instanceof TaxPaymentStatus ? $status : TaxPaymentStatus::from($status);

        if ($status === TaxPaymentStatus::Failed) {
            return;
        }

        if (empty($data['paid_at'])) {
            throw ValidationException::withMessages(['paid_at' => [__('The date of the payment is required.')]]);
        }

        if ($status === TaxPaymentStatus::Paid && CarbonImmutable::parse($data['paid_at'])->gt(CarbonImmutable::today())) {
            throw ValidationException::withMessages(['paid_at' => [__('A paid tax payment can\'t be dated in the future.')]]);
        }
    }

    /**
     * Make sure something is left to pay of the obligation of the payment (a receipt's ЄП or ВЗ, or a quarter's ЄП above
     * the income cap), and set the amount to it, unless the code gives one (the API refuses a typed one). A saved
     * payment keeps its amount, when its obligation changes later, until it moves to another one. A failed payment pays
     * nothing, so it is never refused.
     *
     * @param Profile $profile
     * @param TaxPayment $payment The payment, filled with the data.
     * @param bool $hasAmount Whether the code gives the amount (an import, the demo).
     *
     * @return void
     * @throws ValidationException
     */
    protected function takeWhatIsLeft(Profile $profile, TaxPayment $payment, bool $hasAmount): void
    {
        $isOfReceipt = $payment->payment_id !== null;

        if (!$isOfReceipt && !$payment->isOverCap()) {
            return;
        }

        $moved = !$payment->exists || $payment->isDirty($isOfReceipt
            ? ['payment_id', 'tax_type']
            : ['payment_id', 'tax_type', 'period_year', 'period_quarter']);
        $isFailed = $payment->status === TaxPaymentStatus::Failed;
        $isRevived = !$isFailed && $payment->exists && $payment->getOriginal('status') === TaxPaymentStatus::Failed;

        // An imported payment of a quarter may cover its receipts, not only what is above the cap
        if ((!$moved && !$isRevived) || (!$isOfReceipt && $hasAmount)) {
            return;
        }

        $accrued = $isOfReceipt ? $this->accruedOfReceipt($payment) : $this->accruedOverCap($profile, $payment);
        $left = $accrued->minus($this->paidByOthers($payment));

        if (!$isFailed && !$left->isPositive()) {
            throw ValidationException::withMessages($isOfReceipt
                ? ['payment_id' => [__('This tax of the receipt is paid already: change that payment instead.')]]
                : ['period_quarter' => [__('The quarter owes no more ЄП above the income cap.')]]);
        }

        if ($moved && !$hasAmount) {
            $payment->amount = Decimal::money($left->isPositive() ? $left : $accrued);
        }
    }

    /**
     * Get the ЄП or ВЗ, which the payment's receipt accrued, and lock the receipt, so two payments at once can't both
     * take what is left of it.
     *
     * @param TaxPayment $payment
     *
     * @return BigDecimal
     */
    protected function accruedOfReceipt(TaxPayment $payment): BigDecimal
    {
        $receipt = Payment::query()->lockForUpdate()->findOrFail($payment->payment_id);

        return Decimal::of($payment->tax_type === TaxType::SingleTax ? $receipt->single_tax_uah : $receipt->military_levy_uah);
    }

    /**
     * Get what the payment's quarter owes of ЄП above the income cap, and lock the profile, so two payments at once
     * can't both take what is left of it.
     *
     * @param Profile $profile
     * @param TaxPayment $payment
     *
     * @return BigDecimal
     */
    protected function accruedOverCap(Profile $profile, TaxPayment $payment): BigDecimal
    {
        Profile::query()->withoutGlobalScopes()->lockForUpdate()->find($profile->getKey());

        return $this->calculator->overCap($profile, $payment->period_year)[$payment->period_quarter] ?? Decimal::zero();
    }

    /**
     * Get the sum of the other payments of the payment's obligation, which didn't fail.
     *
     * @param TaxPayment $payment
     *
     * @return BigDecimal
     */
    protected function paidByOthers(TaxPayment $payment): BigDecimal
    {
        $query = $payment->payment_id === null
            ? TaxPayment::query()->overCap($payment->period_year)->where('period_quarter', $payment->period_quarter)
            : TaxPayment::query()
                ->where('payment_id', $payment->payment_id)
                ->where('tax_type', $payment->tax_type->value)
                ->where('status', '!=', TaxPaymentStatus::Failed->value);

        return Decimal::sum($query->when($payment->exists, fn ($query) => $query->whereKeyNot($payment->getKey()))->pluck('amount'));
    }

    /**
     * Get what left the account of the payment: the amount in the account's currency, required from a foreign-currency
     * account, whose bank sold it at its own rate, and none from a UAH account.
     *
     * @param array $data
     *
     * @return array{original_amount: string|null, original_currency: string|null}
     * @throws ValidationException
     */
    protected function original(array $data): array
    {
        $account = empty($data['paid_from_account_id']) ? null : Account::query()->find($data['paid_from_account_id']);

        if ($account === null || $account->currency === 'UAH') {
            return ['original_amount' => null, 'original_currency' => null];
        }

        if (empty($data['original_amount'])) {
            throw ValidationException::withMessages([
                'original_amount' => [__('Enter the amount in :currency, which left the account.', ['currency' => $account->currency])],
            ]);
        }

        return ['original_amount' => Decimal::money($data['original_amount']), 'original_currency' => $account->currency];
    }

    /**
     * Get the period columns of the allocation: a receipt's quarter and month, a month and its quarter, or a
     * quarter without a month.
     *
     * @param TaxType $type
     * @param TaxAllocation $allocation
     * @param array $data
     *
     * @return array{payment_id: int|null, period_year: int, period_quarter: int, period_month: int|null}
     * @throws ValidationException
     */
    protected function period(TaxType $type, TaxAllocation $allocation, array $data): array
    {
        if ($allocation === TaxAllocation::Payment) {
            if ($type === TaxType::SocialContribution) {
                throw ValidationException::withMessages([
                    'allocation' => [__('ЄСВ is allocated to a month or a quarter, not to a receipt.')],
                ]);
            }

            $receipt = Payment::query()->find($data['payment_id'] ?? null);

            if (!$receipt) {
                throw ValidationException::withMessages(['payment_id' => [__('The receipt is not found.')]]);
            }

            return [
                'payment_id' => $receipt->getKey(),
                'period_year' => $receipt->period_year,
                'period_quarter' => $receipt->period_quarter,
                'period_month' => $receipt->period_month,
            ];
        }

        if (empty($data['period_year'])) {
            throw ValidationException::withMessages(['period_year' => [__('The year is required.')]]);
        }

        if ($allocation === TaxAllocation::Month) {
            $month = (int) ($data['period_month'] ?? 0);

            if ($month < 1 || $month > 12) {
                throw ValidationException::withMessages(['period_month' => [__('The month is required.')]]);
            }

            return [
                'payment_id' => null,
                'period_year' => (int) $data['period_year'],
                'period_quarter' => intdiv($month - 1, 3) + 1,
                'period_month' => $month,
            ];
        }

        $quarter = (int) ($data['period_quarter'] ?? 0);

        if ($quarter < 1 || $quarter > 4) {
            throw ValidationException::withMessages(['period_quarter' => [__('The quarter is required.')]]);
        }

        return [
            'payment_id' => null,
            'period_year' => (int) $data['period_year'],
            'period_quarter' => $quarter,
            'period_month' => null,
        ];
    }
}
