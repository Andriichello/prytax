<script setup lang="ts">
import { computed } from 'vue';
import { RouterLink } from 'vue-router';
import type { Payment } from '@/api/types';
import ReceiptHeader from '@/components/payment/ReceiptHeader.vue';
import TaxPaymentBadge from '@/components/taxes/TaxPaymentBadge.vue';
import { useSession } from '@/composables/useSession';
import { t } from '@/i18n';
import { formatAmount, formatCompact } from '@/utils/money';
import { TAX_TYPES } from '@/utils/statuses';
import { RECEIPT_TAXES, receiptTaxLines, receiptTaxRoute } from '@/utils/taxes';

/**
 * A receipt card (design.md §16.4): the head, which links to the receipt, then its ЄП and ВЗ, each with its amount and
 * its payment's status, opening that payment (the recorded one, or a new one, for a user who can record it): ЄП and
 * ВЗ are paid one by one from their rows. A tax of a receipt, corrected after it was paid, has a row for the top-up
 * too. Облік's switches hide the taxes (`taxes`) and add the fees and what is left
 * net (`fees`: «Ком.», «Чисто»). Inside a month card it is `flat`, without its own border.
 */
const { payment, flat = false, taxes: showTaxes = true, fees = null } = defineProps<{
    payment: Payment;
    flat?: boolean;
    taxes?: boolean;
    /** The receipt's fees and net income, in its currency. */
    fees?: { fees: string | null; net: string | null } | null;
}>();

const { can } = useSession();

const taxes = computed(() => RECEIPT_TAXES.flatMap((type) => receiptTaxLines(payment, type))
    .map((line) => ({ ...line, to: receiptTaxRoute(line, payment.id, can('create', 'tax-payments')) })));
</script>

<template>
    <article class="flex flex-col bg-surface" :class="flat ? '' : 'rounded-card border border-line'">
        <ReceiptHeader :payment="payment" :to="{ name: 'payment', params: { id: payment.id } }" class="px-4 pt-3.5 pb-3" />
        <div v-if="showTaxes || fees" class="mx-4 flex flex-col divide-y divide-divider border-t border-dashed border-line-input">
            <component
                :is="tax.to ? RouterLink : 'div'"
                v-for="tax in showTaxes ? taxes : []"
                :key="`${tax.type}-${tax.taxPayment?.id ?? 'new'}`"
                :to="tax.to ?? undefined"
                class="flex min-h-11 items-center gap-2 py-2.5 text-ink no-underline hover:text-ink"
            >
                <span class="min-w-11 shrink-0 text-14 font-semibold whitespace-nowrap">{{ TAX_TYPES[tax.type] }}</span>
                <span class="flex flex-1 items-baseline gap-2">
                    <span class="num text-15 font-semibold">{{ formatAmount(tax.amount) }}</span>
                    <span v-if="tax.topUp" class="text-12 text-warning-text">{{ t('accounting.taxes.topUp') }}</span>
                </span>
                <TaxPaymentBadge :status="tax.taxPayment?.status ?? null" :paid-at="tax.taxPayment?.paid_at" short />
            </component>
            <template v-if="fees">
                <span class="flex items-center gap-2 py-2.5">
                    <span class="min-w-11 shrink-0 text-14 font-semibold whitespace-nowrap">{{ t('money.receiptCard.feesShort') }}</span>
                    <span class="num flex-1 text-15 font-semibold">{{ fees.fees !== null ? formatCompact(fees.fees, payment.currency) : '—' }}</span>
                </span>
                <span class="flex items-center gap-2 py-2.5">
                    <span class="min-w-11 shrink-0 text-14 font-semibold whitespace-nowrap">{{ t('money.receiptCard.netShort') }}</span>
                    <span class="num flex-1 text-15 font-semibold text-positive">{{ fees.net !== null ? formatCompact(fees.net, payment.currency) : '—' }}</span>
                </span>
            </template>
        </div>
        <div class="h-1.5" />
    </article>
</template>
