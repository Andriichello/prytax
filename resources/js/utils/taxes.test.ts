import { describe, expect, it } from 'vitest';
import type { TaxPayment } from '@/api/types';
import { receiptTaxLines, receiptTaxRoute } from '@/utils/taxes';

/** A receipt's payment of a tax with a status, at 2 050.00 unless told otherwise. */
function taxPayment(id: number, taxType: TaxPayment['tax_type'], status: TaxPayment['status'], amount = '2050.00', paidAt = '2026-10-12'): TaxPayment {
    return { id, tax_type: taxType, status, amount, paid_at: paidAt, payment_id: 1 } as TaxPayment;
}

/** A receipt, whose ЄП is as given and whose ВЗ is 410.00, with its payments. */
function receipt(singleTax: string, ...taxPayments: TaxPayment[]) {
    return { single_tax_uah: singleTax, military_levy_uah: '410.00', taxPayments };
}

describe('receiptTaxLines', () => {
    it('takes the payment of the tax, which didn\'t fail, after a failed attempt', () => {
        const paid = receipt('2050.00', taxPayment(1, 'single_tax', 'failed'), taxPayment(2, 'military_levy', 'paid', '410.00'), taxPayment(3, 'single_tax', 'sent'));

        expect(receiptTaxLines(paid, 'single_tax').map((line) => [line.taxPayment?.id, line.amount])).toEqual([[3, '2050.00']]);
        expect(receiptTaxLines(paid, 'military_levy').map((line) => [line.taxPayment?.id, line.amount])).toEqual([[2, '410.00']]);
    });

    it('leaves a tax unpaid, which only failed, so its line records a new payment', () => {
        const [line, ...rest] = receiptTaxLines(receipt('2050.00', taxPayment(1, 'single_tax', 'failed')), 'single_tax');

        expect(rest).toEqual([]);
        expect(line).toEqual({ type: 'single_tax', amount: '2050.00', taxPayment: null, topUp: false, surplus: null });
        expect(receiptTaxRoute(line, 7, true)).toEqual({ name: 'tax-payment-new', query: { payment: 7, tax: 'single_tax' } });
        expect(receiptTaxRoute(line, 7, false)).toBeNull();
    });

    it('adds a top-up, once the receipt was corrected upwards after its payment', () => {
        const lines = receiptTaxLines(receipt('2600.00', taxPayment(1, 'single_tax', 'paid')), 'single_tax');

        expect(lines.map((line) => [line.amount, line.taxPayment?.id ?? null, line.topUp])).toEqual([['2050.00', 1, false], ['550.00', null, true]]);
    });

    it('tells the surplus on the latest payment, once the receipt was corrected downwards', () => {
        const lines = receiptTaxLines(receipt('2000.00', taxPayment(2, 'single_tax', 'paid', '500.00', '2026-10-19'), taxPayment(1, 'single_tax', 'paid')), 'single_tax');

        expect(lines.map((line) => [line.taxPayment?.id, line.surplus])).toEqual([[1, null], [2, '550.00']]);
    });
});
