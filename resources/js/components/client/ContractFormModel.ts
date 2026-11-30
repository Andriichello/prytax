import type { Contract, InvoiceDateFormat } from '@/api/types';
import { clientAddressText } from '@/utils/clients';
import { parseAmount } from '@/utils/money';
import { today } from '@/utils/dates';

/**
 * The fields of a contract's form (M-ContractEdit), which its groups edit: the main fields, the template of the
 * invoices' item description, the hourly rates by work type, each from a date, the name of its invoices' PDFs and
 * the format of their dates, and the payer, which its invoices are billed to instead of the client.
 */
export interface RateDraft {
    key: number;
    charge_type_id: number | null;
    effective_from: string;
    hourly_rate: string;
}

export interface ContractForm {
    name: string;
    number: string;
    subject: string;
    started_at: string;
    ends_at: string;
    currency: string;
    payment_terms_days: string;
    description_template: string;
    rates: RateDraft[];
    /** The template of the invoices' PDF names; empty names them by the number. */
    invoice_file_name: string;
    /** How the invoices write dates; `written` (the month as a word) is the default, saved as none. */
    invoice_date_format: InvoiceDateFormat;
    /** Whether the invoices print the period on two lines (the default) or on one. */
    invoice_period_wrapped: boolean;
    /** The company, which pays the invoices instead of the client; empty bills the client. */
    payer_name: string;
    payer_name_uk: string;
    payer_country: string;
    /** The payer's address as the invoices print it, line by line. */
    payer_address: string;
    payer_tax_id: string;
    payer_vat_number: string;
    payer_email: string;
}

export type ContractGroup = 'main' | 'item' | 'rates' | 'document' | 'payer';

export const CONTRACT_CURRENCIES = ['USD', 'EUR', 'GBP', 'PLN', 'CHF', 'CAD', 'UAH'];

let nextKey = 1;

/** A key for a rate, which the list and the sheet tell it by. */
export const rateKey = (): number => nextKey++;

export function contractForm(contract: Contract | null, currency: string): ContractForm {
    return {
        name: contract?.name ?? '',
        number: contract?.number ?? '',
        subject: contract?.subject ?? '',
        started_at: contract?.started_at ?? today(),
        ends_at: contract?.ends_at ?? '',
        currency: contract?.currency ?? currency,
        payment_terms_days: contract ? (contract.payment_terms_days === null ? '' : String(contract.payment_terms_days)) : '14',
        description_template: contract ? contract.description_template ?? '' : 'IT services in accordance with the {name} dated {started_at:F j, Y}',
        rates: (contract?.rates ?? []).map((rate) => ({
            key: rateKey(),
            charge_type_id: rate.charge_type_id,
            effective_from: rate.effective_from,
            hourly_rate: rate.hourly_rate,
        })),
        invoice_file_name: contract?.invoice_file_name ?? '',
        invoice_date_format: contract?.invoice_date_format ?? 'written',
        invoice_period_wrapped: contract?.invoice_period_wrapped ?? true,
        payer_name: contract?.payer_name ?? '',
        payer_name_uk: contract?.payer_name_uk ?? '',
        payer_country: contract?.payer_country ?? '',
        payer_address: clientAddressText(contract?.payer_address),
        payer_tax_id: contract?.payer_tax_id ?? '',
        payer_vat_number: contract?.payer_vat_number ?? '',
        payer_email: contract?.payer_email ?? '',
    };
}

/** The payer's fields as the API takes them: none of the details without a name, which bills the client. */
function payerFields(form: ContractForm): Record<string, unknown> {
    const name = form.payer_name.trim();
    const value = (text: string): string | null => (name && text.trim()) || null;

    return {
        payer_name: name || null,
        payer_name_uk: value(form.payer_name_uk),
        payer_country: value(form.payer_country),
        payer_address: value(form.payer_address) ? { text: form.payer_address.trim() } : null,
        payer_tax_id: value(form.payer_tax_id),
        payer_vat_number: value(form.payer_vat_number),
        payer_email: value(form.payer_email),
    };
}

/** The fields of a group (or of all of them), as the API takes them. */
export function contractFields(form: ContractForm, group: ContractGroup | 'all'): Record<string, unknown> {
    const parts: Record<ContractGroup, Record<string, unknown>> = {
        main: {
            name: form.name.trim(),
            number: form.number.trim() || null,
            subject: form.subject.trim() || null,
            started_at: form.started_at,
            ends_at: form.ends_at || null,
            currency: form.currency,
            payment_terms_days: form.payment_terms_days === '' ? null : Number(form.payment_terms_days),
        },
        item: { description_template: form.description_template.trim() || null },
        rates: {
            rates: form.rates.map((rate) => ({
                charge_type_id: rate.charge_type_id,
                effective_from: rate.effective_from,
                hourly_rate: parseAmount(rate.hourly_rate) ?? rate.hourly_rate,
            })),
        },
        document: {
            invoice_file_name: form.invoice_file_name.trim() || null,
            invoice_date_format: form.invoice_date_format === 'written' ? null : form.invoice_date_format,
            invoice_period_wrapped: form.invoice_period_wrapped,
        },
        payer: payerFields(form),
    };

    return group === 'all' ? { ...parts.main, ...parts.item, ...parts.rates, ...parts.document, ...parts.payer } : parts[group];
}
