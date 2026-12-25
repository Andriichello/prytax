/**
 * The taxes of a receipt: what it accrued, its payments and what is left to pay.
 */

import type { RouteLocationRaw } from 'vue-router';
import type { Amount, Payment, ReceiptTaxType, TaxPayment, TaxType } from '@/api/types';
import { compareAmounts, subtractAmounts, sumAmounts } from '@/utils/money';

/** The taxes, which a receipt accrues, in their order. */
export const RECEIPT_TAXES: ReceiptTaxType[] = ['single_tax', 'military_levy'];

type TaxedReceipt = Pick<Payment, 'single_tax_uah' | 'military_levy_uah' | 'taxPayments'>;

/** A line of a receipt's tax: one of its payments, or what is left to pay (`taxPayment` is null). */
export interface ReceiptTaxLine {
    type: ReceiptTaxType;
    amount: Amount;
    taxPayment: TaxPayment | null;
    /** What is left after a payment, as the receipt was corrected since. */
    topUp: boolean;
    /** What the payments pay beyond the receipt's tax, on the last one of them; else null. */
    surplus: Amount | null;
}

/** What the receipt accrued of the tax. */
export function receiptTaxAccrued(receipt: TaxedReceipt, type: ReceiptTaxType): Amount {
    return type === 'single_tax' ? receipt.single_tax_uah : receipt.military_levy_uah;
}

/** The payments of a receipt's tax, which didn't fail, the earliest first. */
export function receiptTaxPayments(taxPayments: TaxPayment[] | undefined, type: TaxType): TaxPayment[] {
    return (taxPayments ?? [])
        .filter((item) => item.tax_type === type && item.status !== 'failed')
        .sort((a, b) => (a.paid_at ?? '').localeCompare(b.paid_at ?? '') || a.id - b.id);
}

/**
 * What the receipt accrued of the tax less its payments, which didn't fail: above zero, it is left to pay; below, it
 * is paid beyond the tax (design.md §8.5).
 */
export function receiptTaxLeft(receipt: TaxedReceipt, type: ReceiptTaxType): Amount {
    return subtractAmounts(receiptTaxAccrued(receipt, type), sumAmounts(...receiptTaxPayments(receipt.taxPayments, type).map((item) => item.amount)));
}

/**
 * The lines of a receipt's ЄП or ВЗ, as on Податки's ledger: its payments, which didn't fail, and what they leave to
 * pay. Without a payment the tax is unpaid, whatever attempts failed, so its line records a new one.
 */
export function receiptTaxLines(receipt: TaxedReceipt, type: ReceiptTaxType): ReceiptTaxLine[] {
    const payments = receiptTaxPayments(receipt.taxPayments, type);
    const left = receiptTaxLeft(receipt, type);
    const sign = compareAmounts(left, '0');

    const lines: ReceiptTaxLine[] = payments.map((taxPayment, index) => ({
        type,
        amount: taxPayment.amount,
        taxPayment,
        topUp: false,
        surplus: sign < 0 && index === payments.length - 1 ? subtractAmounts('0', left) : null,
    }));

    if (sign > 0 || payments.length === 0) {
        lines.push({ type, amount: left, taxPayment: null, topUp: payments.length > 0, surplus: null });
    }

    return lines;
}

/** Where a line leads: its payment, or a new one, for a user who can record it. */
export function receiptTaxRoute(line: ReceiptTaxLine, receiptId: number, canPay: boolean): RouteLocationRaw | null {
    if (line.taxPayment) {
        return { name: 'tax-payment', params: { id: line.taxPayment.id } };
    }

    return canPay ? { name: 'tax-payment-new', query: { payment: receiptId, tax: line.type } } : null;
}
