<script setup lang="ts">
import { RouterLink } from 'vue-router';
import type { Payment, ReceiptTaxType } from '@/api/types';
import VirtualMarker from '@/components/invoice/VirtualMarker.vue';
import TaxPaymentBadge from '@/components/taxes/TaxPaymentBadge.vue';
import MiddleTruncate from '@/components/ui/MiddleTruncate.vue';
import { useSession } from '@/composables/useSession';
import { t } from '@/i18n';
import { formatDayMonthWords } from '@/utils/dates';
import { formatAmount, formatCompact, formatMoney, multiplyDecimals } from '@/utils/money';
import { RECEIPT_TAXES, receiptTaxLines, receiptTaxRoute } from '@/utils/taxes';

/**
 * Receipts as desktop Облік lists them (D-Accounting, design.md §17.4): an optional dark header (a month or an
 * invoice, its count and its total), then a table, whose columns keep their widths (owner #70–#72): Інвойс (the
 * number and the client) · Дата · Сума (on a green pill) · Курс НБУ · Дохід ₴ · ЄП 5 % · ВЗ 1 %. ЄП and ВЗ show the
 * amount with the status badge under it, so a long badge never meets Дохід; each opens its payment, with a hover of
 * its own (and a top-up, once the receipt was corrected after it was paid, stands under it the same way). With `fees`, a second line of the receipt's row, under a dashed line, in the same grid: the net income
 * under the amount (in its currency) and under Дохід (in hryvnias, at the receipt's NBU rate, at which its taxes count
 * too; once for a hryvnia receipt), and the fees under ЄП. The row with its line is one block, which a solid divider
 * parts from the next, with one hover, and opens the receipt wherever it is clicked. The columns follow the table's
 * own width (a container query): under 850 px the date goes under the invoice, and the income in hryvnias and the NBU
 * rate under the amount (and the net in hryvnias under the net); under 560 px the columns narrow, and the invoice takes a line of its own over them.
 */
const { receipts, title = undefined, count = undefined, total = undefined, taxes: showTaxes = true, feesOf = null } = defineProps<{
    receipts: Payment[];
    title?: string;
    count?: string;
    total?: string;
    taxes?: boolean;
    /** The fees and net income of a receipt, in its currency, when «Комісії й чисто» is on. */
    feesOf?: ((receipt: Payment) => { fees: string | null; net: string | null } | null) | null;
}>();

const { can } = useSession();

const columns = 'grid-cols-[minmax(0,1fr)_116px_104px_104px] gap-x-3 gap-y-1.5 @min-[560px]:grid-cols-[minmax(0,1fr)_132px_116px_116px] @min-[560px]:gap-4 @min-[850px]:grid-cols-[minmax(0,1fr)_84px_112px_68px_118px_112px_112px] @min-[850px]:gap-3';

/** A receipt's net income in hryvnias: its own for a hryvnia receipt, else at its NBU rate; null when unknown. */
function netUah(receipt: Payment, net: string | null | undefined): string | null {
    if (net === null || net === undefined) {
        return null;
    }

    if (receipt.currency === 'UAH') {
        return net;
    }

    return receipt.nbu_rate ? multiplyDecimals(net, receipt.nbu_rate) : null;
}

/** The lines of a receipt's tax, each with where it leads. */
const linesOf = (receipt: Payment, type: ReceiptTaxType) => receiptTaxLines(receipt, type)
    .map((line) => ({ ...line, to: receiptTaxRoute(line, receipt.id, can('create', 'tax-payments')) }));
</script>

<template>
    <section class="@container overflow-hidden rounded-card border border-line bg-surface" :aria-label="title">
        <div v-if="title" class="flex items-center justify-between bg-panel px-5 py-3.5 text-white">
            <span class="flex flex-col">
                <span class="text-17 font-semibold">{{ title }}</span>
                <span v-if="count" class="text-12 text-on-ink-3">{{ count }}</span>
            </span>
            <span v-if="total" class="num text-18 font-bold">{{ total }}</span>
        </div>
        <div class="grid border-b border-line px-5 py-2.5 text-12 text-ink-3" :class="columns">
            <span>{{ t('money.receiptTable.invoice') }}</span>
            <span class="hidden @min-[850px]:block">{{ t('core.common.date') }}</span>
            <span class="text-right">{{ t('invoices.table.amount') }}</span>
            <span class="hidden text-right @min-[850px]:block">{{ t('money.receiptTable.nbuRate') }}</span>
            <span class="hidden text-right @min-[850px]:block">{{ t('money.receiptTable.income') }}</span>
            <span class="text-right">{{ showTaxes ? t('money.receiptTable.singleTax') : '' }}</span>
            <span class="text-right">{{ showTaxes ? t('money.receiptTable.militaryLevy') : '' }}</span>
        </div>
        <div
            v-for="(receipt, index) in receipts"
            :key="receipt.id"
            class="relative hover:bg-paper-light"
            :class="index > 0 ? 'border-t border-divider' : ''"
        >
            <div class="grid items-center px-5 py-3.5" :class="columns">
                <RouterLink
                    :to="{ name: 'payment', params: { id: receipt.id } }"
                    class="flex min-w-0 flex-col gap-0.5 text-ink no-underline after:absolute after:inset-0 hover:text-ink @max-[560px]:col-span-4"
                >
                    <VirtualMarker v-if="receipt.invoice?.source === 'virtual'" class="self-start" />
                    <MiddleTruncate v-else :text="receipt.invoice?.number ?? '—'" class="num text-14 font-semibold" />
                    <span class="truncate text-13 text-ink-2">{{ receipt.invoice?.client?.name }}</span>
                    <span class="text-12 text-ink-3 @min-[850px]:hidden">{{ formatDayMonthWords(receipt.received_at) }}</span>
                </RouterLink>
                <span class="hidden text-13 text-ink-2 @min-[850px]:block">{{ formatDayMonthWords(receipt.received_at) }}</span>
                <span class="flex flex-col items-end gap-1 @max-[560px]:col-start-2">
                    <span class="num rounded-badge bg-positive-soft px-2 py-0.5 text-13 font-semibold whitespace-nowrap text-positive">{{ formatMoney(receipt.amount, receipt.currency) }}</span>
                    <template v-if="receipt.currency !== 'UAH'">
                        <span class="num text-14 font-bold whitespace-nowrap @min-[850px]:hidden">{{ formatMoney(receipt.uah_amount, 'UAH') }}</span>
                        <span class="num text-11 text-ink-3 @min-[850px]:hidden">{{ formatAmount(receipt.nbu_rate) }} ₴</span>
                    </template>
                </span>
                <span class="num hidden text-right text-12 text-ink-3 @min-[850px]:block">{{ receipt.currency !== 'UAH' ? `${formatAmount(receipt.nbu_rate)} ₴` : '—' }}</span>
                <span class="num hidden text-right text-14 font-bold @min-[850px]:block">{{ formatMoney(receipt.uah_amount, 'UAH') }}</span>
                <template v-if="showTaxes">
                    <span v-for="type in RECEIPT_TAXES" :key="type" class="-mx-2 -my-1.5 flex flex-col">
                        <component
                            :is="line.to ? RouterLink : 'span'"
                            v-for="line in linesOf(receipt, type)"
                            :key="line.taxPayment?.id ?? 'new'"
                            :to="line.to ?? undefined"
                            class="relative z-[1] flex flex-col items-end gap-1 rounded-lg px-2 py-1.5 text-ink no-underline hover:text-ink"
                            :class="line.to ? 'hover:bg-sunk' : ''"
                        >
                            <span v-if="line.topUp" class="text-11 text-warning-text">{{ t('accounting.taxes.topUp') }}</span>
                            <span class="num text-14 font-semibold">{{ formatAmount(line.amount) }}</span>
                            <TaxPaymentBadge :status="line.taxPayment?.status ?? null" :paid-at="line.taxPayment?.paid_at" short />
                        </component>
                    </span>
                </template>
                <template v-else><span /><span /></template>
            </div>
            <div v-if="feesOf && feesOf(receipt)" class="grid items-center border-t border-dashed border-line-input px-5 py-2 text-13" :class="columns">
                <span />
                <span class="hidden @min-[850px]:block" />
                <span class="flex flex-col items-end gap-0.5">
                    <span v-if="receipt.currency !== 'UAH'" class="num font-semibold whitespace-nowrap text-positive">
                        <span class="font-sans text-12 font-normal text-ink-3">{{ t('money.receiptCard.netShort') }}</span>
                        {{ feesOf(receipt)?.net !== null ? formatCompact(feesOf(receipt)!.net!, receipt.currency) : '—' }}
                    </span>
                    <span class="num font-semibold whitespace-nowrap text-positive @min-[850px]:hidden">
                        <span v-if="receipt.currency === 'UAH'" class="font-sans text-12 font-normal text-ink-3">{{ t('money.receiptCard.netShort') }}</span>
                        {{ netUah(receipt, feesOf(receipt)?.net) !== null ? formatCompact(netUah(receipt, feesOf(receipt)?.net), 'UAH') : '—' }}
                    </span>
                </span>
                <span class="hidden @min-[850px]:block" />
                <span class="num hidden items-baseline justify-end gap-1.5 font-semibold whitespace-nowrap text-positive @min-[850px]:flex">
                    <span class="font-sans text-12 font-normal text-ink-3">{{ t('money.receiptCard.netShort') }}</span>
                    {{ netUah(receipt, feesOf(receipt)?.net) !== null ? formatCompact(netUah(receipt, feesOf(receipt)?.net), 'UAH') : '—' }}
                </span>
                <span class="num text-right whitespace-nowrap">
                    <span class="font-sans text-12 text-ink-3">{{ t('money.receiptCard.feesShort') }}</span>
                    {{ feesOf(receipt)?.fees !== null ? formatCompact(feesOf(receipt)!.fees!, receipt.currency) : '—' }}
                </span>
                <span />
            </div>
        </div>
    </section>
</template>
