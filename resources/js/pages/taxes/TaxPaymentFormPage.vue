<script setup lang="ts">
import { computed, ref } from 'vue';
import { useRoute, useRouter } from 'vue-router';
import { api, newIdempotencyKey } from '@/api/client';
import type { Account, ApiResponse, Payment, ReceiptTaxType, TaxLedger, TaxPayment } from '@/api/types';
import SubScreen from '@/components/layout/SubScreen.vue';
import ReceiptHeader from '@/components/payment/ReceiptHeader.vue';
import TaxPaymentFields, { type TaxPaymentDraft } from '@/components/taxes/TaxPaymentFields.vue';
import ConfirmSheet from '@/components/ui/ConfirmSheet.vue';
import LoadState from '@/components/ui/LoadState.vue';
import PrimaryButton from '@/components/ui/PrimaryButton.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import { useLoader } from '@/composables/useLoader';
import { useSession } from '@/composables/useSession';
import { t } from '@/i18n';
import { quarterLabel, today } from '@/utils/dates';
import { errorMessage, fieldError } from '@/utils/errors';
import { compareAmounts, formatAmount, parseAmount, subtractAmounts, sumAmounts } from '@/utils/money';
import { TAX_TYPES } from '@/utils/statuses';
import { RECEIPT_TAXES, receiptTaxAccrued, receiptTaxLeft, receiptTaxPayments } from '@/utils/taxes';

/**
 * Сплата ЄП / ВЗ (M-TaxPaymentNew, design.md §8.4, §16.5): a tax of one receipt. The receipt's head, read-only; the
 * tax, ЄП | ВЗ, whose switch opens the receipt's payment of the other tax; the amount, which can't be changed: what is
 * left of the receipt's tax, or, for a recorded payment, its own amount, with a line telling when it no longer matches
 * the receipt; then the date, the status, the account, the requisites and the payment order's number. A receipt pays
 * each tax once, so a new payment of a tax, of which nothing is left, opens the payment it has.
 *
 * With `?year=&quarter=` instead of a receipt, it pays the quarter's ЄП above the income cap, which no receipt has.
 */

const route = useRoute();
const router = useRouter();
const { can } = useSession();
const { profileId, path, settings } = useCurrentProfile();

const taxPaymentId = computed(() => (route.params.id ? Number(route.params.id) : null));
const routeKey = computed(() => route.fullPath);

const existing = ref<TaxPayment | null>(null);
const payment = ref<Payment | null>(null);
const accounts = ref<Account[]>([]);
const taxType = ref<ReceiptTaxType>('single_tax');
/** The quarter, whose ЄП above the income cap is paid, with what is left of it; null for a receipt's tax. */
const overCap = ref<{ year: number; quarter: number; left: string | null } | null>(null);

const form = ref<TaxPaymentDraft>({ paid_at: today(), status: 'paid', paid_from_account_id: null, original_amount: '', reference: '' });

const { error: loadError, loading, reload } = useLoader(async (signal) => {
    const record = taxPaymentId.value === null
        ? null
        : (await api.get<ApiResponse<TaxPayment>>(path(`tax-payments/${taxPaymentId.value}`), undefined, signal)).data;
    const receiptId = record ? record.payment_id : Number(route.query.payment) || null;
    const [receipt, quarter, accountList] = await Promise.all([
        receiptId === null
            ? null
            : api.get<ApiResponse<Payment>>(path(`payments/${receiptId}`), { include: ['invoice.client', 'taxPayments', 'taxRule'] }, signal),
        receiptId === null ? loadOverCap(record, signal) : null,
        api.all<Account>(path('accounts'), {}, signal),
    ]);
    const wanted = record?.tax_type ?? route.query.tax;

    existing.value = record;
    payment.value = receipt?.data ?? null;
    overCap.value = quarter;
    accounts.value = accountList;
    taxType.value = receipt && RECEIPT_TAXES.includes(wanted as ReceiptTaxType) ? wanted as ReceiptTaxType : 'single_tax';

    const paid = record === null && receipt ? receiptTaxPayments(receipt.data.taxPayments, taxType.value) : [];

    if (receipt && paid.length > 0 && compareAmounts(receiptTaxLeft(receipt.data, taxType.value), '0') <= 0) {
        await router.replace({ name: 'tax-payment', params: { id: paid[0].id } });

        return true;
    }

    form.value = record
        ? {
            paid_at: record.paid_at ?? '',
            status: record.status,
            paid_from_account_id: record.paid_from_account_id,
            original_amount: record.original_amount ?? '',
            reference: record.reference ?? '',
        }
        : { paid_at: today(), status: 'paid', paid_from_account_id: settings.value?.taxes.default_account_id ?? null, original_amount: '', reference: '' };

    return true;
}, [profileId, routeKey]);

/** The quarter of the payment or of the URL, with what the ledger says is left of its ЄП above the income cap. */
async function loadOverCap(record: TaxPayment | null, signal: AbortSignal): Promise<{ year: number; quarter: number; left: string | null }> {
    const year = record?.period_year ?? Number(route.query.year);
    const quarter = record?.period_quarter ?? Number(route.query.quarter);

    if (record) {
        return { year, quarter, left: null };
    }

    const { data } = await api.get<ApiResponse<TaxLedger>>(path(`taxes/${year}/ledger`), { quarter: [quarter], tax_type: ['single_tax'], status: ['unpaid'] }, signal);

    return { year, quarter, left: data.months.flatMap((month) => month.items).find((item) => item.over_cap)?.amount ?? null };
}

const taxOptions = computed(() => RECEIPT_TAXES.map((value) => ({ value, label: TAX_TYPES[value] })));

/** Open the receipt's payment of the other tax: the one recorded, or a new one. */
function switchTax(next: ReceiptTaxType): void {
    if (!payment.value || next === taxType.value) {
        return;
    }

    const other = compareAmounts(receiptTaxLeft(payment.value, next), '0') <= 0 ? receiptTaxPayments(payment.value.taxPayments, next)[0] : undefined;

    void router.replace(other
        ? { name: 'tax-payment', params: { id: other.id } }
        : { name: 'tax-payment-new', query: { payment: payment.value.id, tax: next } });
}

/** A recorded payment's own amount, or what is left to pay: of the receipt's tax, or of the quarter above the cap. */
const amount = computed(() => {
    if (existing.value) {
        return existing.value.amount;
    }

    return payment.value ? receiptTaxLeft(payment.value, taxType.value) : overCap.value?.left ?? null;
});
/** What the receipt accrued of the tax, at the rate of its tax rules. */
const accrued = computed(() => (payment.value ? receiptTaxAccrued(payment.value, taxType.value) : null));
const recorded = computed(() => sumAmounts(...receiptTaxPayments(payment.value?.taxPayments, taxType.value).map((item) => item.amount)));

/** What a new payment tops up, or how the recorded ones differ from the receipt, which was corrected since. */
const difference = computed(() => {
    if (!accrued.value || compareAmounts(recorded.value, '0') === 0 || compareAmounts(recorded.value, accrued.value) === 0 || existing.value?.status === 'failed') {
        return null;
    }

    const figures = { accrued: formatAmount(accrued.value), recorded: formatAmount(recorded.value) };

    return existing.value
        ? t('accounting.taxPayment.accruedNow', { ...figures, difference: formatAmount(subtractAmounts(accrued.value, recorded.value)) })
        : t('accounting.taxPayment.topUpOf', figures);
});
const ratePercent = computed(() => {
    const rate = taxType.value === 'single_tax' ? payment.value?.taxRule?.single_tax_rate : payment.value?.taxRule?.military_levy_rate;

    return rate ? `${Number((Number(rate) * 100).toFixed(2))} %` : '';
});

const requisiteQuery = computed(() => ({
    tax_type: taxType.value,
    period_year: payment.value?.period_year ?? overCap.value?.year ?? Number(today().slice(0, 4)),
    period_quarter: payment.value?.period_quarter ?? overCap.value?.quarter,
    date: form.value.paid_at || undefined,
}));

const isForeign = computed(() => {
    const account = accounts.value.find((item) => item.id === form.value.paid_from_account_id);

    return !!account && account.currency !== 'UAH';
});

/** Back where the form was opened from: Податки, Облік, the receipt or its record. */
function leave(): void {
    if (window.history.state?.back) {
        router.back();
    } else {
        void router.replace(payment.value ? { name: 'payment', params: { id: payment.value.id } } : { name: 'taxes' });
    }
}

/* Saving */
const idempotencyKey = newIdempotencyKey();
const saving = ref(false);
const saveError = ref<unknown>(null);

async function save(): Promise<void> {
    saving.value = true;
    saveError.value = null;

    const body = {
        tax_type: taxType.value,
        ...(payment.value ? { payment_id: payment.value.id } : { period_year: overCap.value?.year, period_quarter: overCap.value?.quarter }),
        status: form.value.status,
        paid_at: form.value.paid_at || null,
        paid_from_account_id: form.value.paid_from_account_id,
        original_amount: isForeign.value ? parseAmount(form.value.original_amount) ?? form.value.original_amount : null,
        reference: form.value.reference.trim() || null,
    };

    try {
        if (existing.value) {
            await api.patch(path(`tax-payments/${existing.value.id}`), body);
        } else {
            await api.post(path('tax-payments'), body, { 'Idempotency-Key': idempotencyKey });
        }

        leave();
    } catch (caught) {
        saveError.value = caught;
    } finally {
        saving.value = false;
    }
}

const fieldErrors = computed(() => ({
    paid_at: fieldError(saveError.value, 'paid_at'),
    paid_from_account_id: fieldError(saveError.value, 'paid_from_account_id'),
    original_amount: fieldError(saveError.value, 'original_amount'),
    reference: fieldError(saveError.value, 'reference'),
}));
const generalError = computed(() => (saveError.value && !Object.values(fieldErrors.value).some(Boolean) ? errorMessage(saveError.value) : null));

/* Deleting */
const deleteOpen = ref(false);
const deleting = ref(false);
const deleteError = ref<string | null>(null);

async function remove(): Promise<void> {
    deleting.value = true;
    deleteError.value = null;

    try {
        await api.delete(path(`tax-payments/${existing.value!.id}`));
        deleteOpen.value = false;
        leave();
    } catch (caught) {
        deleteError.value = errorMessage(caught);
    } finally {
        deleting.value = false;
    }
}
</script>

<template>
    <SubScreen :title="t('accounting.taxPayment.title')" :back="{ name: 'taxes' }">
        <LoadState :loading="loading && !payment && !overCap" :error="loadError" @retry="reload">
            <template v-if="payment || overCap">
                <div v-if="overCap" class="flex flex-col gap-1.5 rounded-card border border-line bg-surface px-4 py-3.5">
                    <span class="flex items-baseline justify-between gap-3">
                        <span class="text-16 font-semibold">{{ t('accounting.taxPayment.overCapTitle') }}</span>
                        <span class="text-14 text-ink-2">{{ quarterLabel(overCap.quarter) }} {{ overCap.year }}</span>
                    </span>
                    <span class="text-13 leading-[1.45] text-ink-3">{{ t('accounting.taxPayment.overCapExplained') }}</span>
                </div>
                <div v-if="payment" class="flex flex-col gap-1.5">
                    <span class="text-13 font-medium text-ink-2">{{ t('core.common.receipt') }}</span>
                    <ReceiptHeader :payment="payment" class="rounded-card border border-line bg-surface px-4 py-3.5" />
                </div>

                <div v-if="payment" class="flex flex-col gap-1.5">
                    <span class="text-13 font-medium text-ink-2">{{ t('core.common.tax') }}</span>
                    <SegmentedControl :model-value="taxType" :label="t('core.common.tax')" size="lg" :options="taxOptions" @update:model-value="switchTax" />
                    <span class="text-12 text-ink-3">{{ t('accounting.taxPayment.receiptOnly') }}</span>
                </div>

                <div class="flex flex-col gap-1.5">
                    <span class="text-13 font-medium text-ink-2">{{ t('accounting.taxPayment.amountUah') }}</span>
                    <div class="flex items-center justify-between gap-3 rounded-control border border-line bg-muted px-4 py-3">
                        <span class="num text-20 font-semibold">{{ amount === null ? '—' : formatAmount(amount) }}</span>
                        <span v-if="payment && !difference" class="flex flex-col items-end text-right text-12 text-ink-2">
                            <span>{{ t('accounting.taxPayment.accruedFrom', { rate: ratePercent, base: formatAmount(payment.uah_amount) }) }}</span>
                            <span>{{ t('accounting.taxPayment.accruedFromReceipt') }}</span>
                        </span>
                    </div>
                    <span v-if="difference" class="text-13 text-warning-text">{{ difference }}</span>
                    <span v-if="overCap && amount === null" class="text-13 text-warning-text">{{ t('accounting.taxPayment.overCapNone') }}</span>
                </div>

                <TaxPaymentFields
                    v-model="form"
                    :accounts="accounts"
                    :amount="amount"
                    :requisite-query="requisiteQuery"
                    :errors="fieldErrors"
                />

                <p v-if="generalError" class="m-0 text-14 text-negative" role="alert">{{ generalError }}</p>

                <button
                    v-if="existing && can('delete', 'tax-payments')"
                    type="button"
                    class="flex min-h-11 items-center self-center text-15 font-medium text-negative"
                    @click="deleteOpen = true"
                >
                    {{ t('accounting.taxPayment.deletePayment') }}
                </button>
            </template>
        </LoadState>

        <template v-if="(payment || overCap) && can(existing ? 'update' : 'create', 'tax-payments')" #footer>
            <PrimaryButton :busy="saving" :disabled="loading || amount === null" @click="save">
                {{ t('accounting.taxPayment.savePayment') }}
            </PrimaryButton>
        </template>

        <ConfirmSheet
            v-model:open="deleteOpen"
            :title="t('accounting.taxPayment.deleteQuestion')"
            :confirm-label="t('core.common.delete')"
            destructive
            :busy="deleting"
            :error="deleteError"
            @confirm="remove"
        >
            <p class="m-0">{{ t('accounting.taxPayment.deleteExplained') }}</p>
        </ConfirmSheet>
    </SubScreen>
</template>
