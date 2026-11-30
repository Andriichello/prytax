import type { Client, InvoiceDateFormat, InvoiceLocale, InvoiceTexts, InvoiceWarning, Profile } from '@/api/types';

/**
 * The payment purpose of an invoice, as the API's PaymentPurposeRenderer renders it (design.md §4.1), for the
 * previews of the forms: the whitelisted placeholders filled in the invoice's language, and the warnings of a
 * reference, which SWIFT or SEPA can't carry in a foreign currency.
 */

/** The placeholders a template may use, in the order the forms offer them. */
export const PURPOSE_PLACEHOLDERS = [
    'services',
    'invoice.number',
    'invoice.date',
    'period.start',
    'period.end',
    'contract.name',
    'contract.number',
    'contract.date',
    'client.name',
    'profile.name',
] as const;

export type PurposePlaceholder = (typeof PURPOSE_PLACEHOLDERS)[number];

/** The values of the placeholders; one without a value stays as it is. */
export type PurposeValues = Partial<Record<PurposePlaceholder, string | null>>;

/** What a preview of a payment purpose knows of its invoice: a saved draft, the form of one, or a sample. */
export interface PurposeSample {
    number: string | null;
    issuedAt: string | null;
    periodStart: string | null;
    periodEnd: string | null;
    contract: {
        name: string;
        number: string | null;
        started_at: string;
        subject: string | null;
        payer_name?: string | null;
        payer_name_uk?: string | null;
        invoice_date_format?: InvoiceDateFormat | null;
    } | null;
    client: Pick<Client, 'name' | 'legal_name' | 'name_uk' | 'legal_name_uk'> | null;
    profile: Pick<Profile, 'full_name' | 'full_name_en'> | null;
}

/** The length of a SWIFT (MT103 field 70) or SEPA payment reference. */
export const REFERENCE_LENGTH = 140;

/** The characters of a SWIFT payment reference (the X character set). */
const REFERENCE_CHARSET = /^[A-Za-z0-9/\-?:().,'+ ]*$/;

const PLACEHOLDER = /\{([a-z_]+(?:\.[a-z_]+)?)\}/g;

const MONTHS = ['Jan', 'Feb', 'Mar', 'Apr', 'May', 'Jun', 'Jul', 'Aug', 'Sep', 'Oct', 'Nov', 'Dec'];

/** The Ukrainian month of a day ("жовтня"), whatever the language of the screens. */
const UKRAINIAN_MONTH = new Intl.DateTimeFormat('uk', { day: 'numeric', month: 'long', timeZone: 'UTC' });

/** The Ukrainian month of a date standing alone, whose first three letters Carbon's Ukrainian `M` writes. */
const UKRAINIAN_MONTH_ALONE = new Intl.DateTimeFormat('uk', { month: 'long', timeZone: 'UTC' });

/** The date formats of a contract's invoices, in the order the contract's form offers them. */
export const INVOICE_DATE_FORMATS: InvoiceDateFormat[] = ['written', 'day_month_year', 'dotted', 'slashed', 'us_slashed', 'iso'];

/**
 * A date of an invoice's document in its language and its contract's date format, as the API's DocumentDate writes
 * it: by default `Oct 31, 2026` in English and `31 жовтня 2026` in Ukrainian; `31 Oct 2026`, `31.10.2026`,
 * `31/10/2026`, `10/31/2026` or `2026-10-31` in the other formats.
 */
export function documentDate(date: string | null | undefined, locale: InvoiceLocale, format: InvoiceDateFormat | null = null): string {
    if (!date) {
        return '';
    }

    const [year = '', month = '', day = ''] = date.slice(0, 10).split('-');
    const shortMonth = locale === 'uk'
        ? UKRAINIAN_MONTH_ALONE.format(new Date(Date.UTC(Number(year), Number(month) - 1, 1))).slice(0, 3)
        : MONTHS[Number(month) - 1];

    switch (format) {
        case 'day_month_year':
            return `${Number(day)} ${shortMonth} ${year}`;
        case 'dotted':
            return `${day}.${month}.${year}`;
        case 'slashed':
            return `${day}/${month}/${year}`;
        case 'us_slashed':
            return `${month}/${day}/${year}`;
        case 'iso':
            return `${year}-${month}-${day}`;
        default:
            break;
    }

    if (locale === 'uk') {
        const genitive = UKRAINIAN_MONTH.formatToParts(new Date(Date.UTC(Number(year), Number(month) - 1, Number(day))))
            .find((part) => part.type === 'month')?.value;

        return `${Number(day)} ${genitive ?? month} ${year}`;
    }

    return `${shortMonth} ${Number(day)}, ${year}`;
}

/**
 * Insert the text at the caret of a text (its end, when there is none), and give the new text with the caret after
 * the inserted one.
 */
export function insertAtCaret(text: string, caret: number | null, inserted: string): { text: string; caret: number } {
    const at = Math.min(caret ?? text.length, text.length);

    return { text: text.slice(0, at) + inserted + text.slice(at), caret: at + inserted.length };
}

/**
 * Fill the template's placeholders with the values; one without a value stays as it is.
 */
export function renderPurpose(template: string, values: PurposeValues): string {
    return template.replace(PLACEHOLDER, (match, name: string) => values[name as PurposePlaceholder] ?? match);
}

/**
 * The placeholders of the template, which aren't in the whitelist.
 */
export function unknownPlaceholders(template: string): string[] {
    const names = [...template.matchAll(PLACEHOLDER)].map((match) => match[1]!);

    return [...new Set(names.filter((name) => !(PURPOSE_PLACEHOLDERS as readonly string[]).includes(name)))];
}

/**
 * The warnings of a payment purpose in the currency: none in hryvnias; in another currency, when it is longer than
 * a SWIFT or SEPA reference, or has characters outside of the SWIFT set.
 */
export function purposeWarnings(purpose: string, currency: string | null): InvoiceWarning[] {
    if (!currency || currency === 'UAH') {
        return [];
    }

    return [
        ...([...purpose].length > REFERENCE_LENGTH ? ['payment_purpose_too_long' as const] : []),
        ...(REFERENCE_CHARSET.test(purpose) ? [] : ['payment_purpose_charset' as const]),
    ];
}

/**
 * The name of the party billed in the language: the contract's payer, when it has one, or else the client's legal
 * name (the Ukrainian one in Ukrainian, when it is filled in), as the API's Invoice::billedPartyIn gives it.
 */
function billedName(sample: PurposeSample, locale: InvoiceLocale): string | null {
    const { client, contract } = sample;

    if (contract?.payer_name) {
        return (locale === 'uk' ? contract.payer_name_uk : null) || contract.payer_name;
    }

    const ukrainianClient = locale === 'uk' ? client?.legal_name_uk || client?.name_uk : null;

    return client ? ukrainianClient || client.legal_name || client.name : null;
}

/**
 * The values of the placeholders for the sample in the language, as the API fills them: the contract's subject or
 * the built-in word for services, dates in the language, and the parties' names in it.
 */
export function purposeValues(sample: PurposeSample, locale: InvoiceLocale, texts: InvoiceTexts | null): PurposeValues {
    const { contract, profile } = sample;
    const format = contract?.invoice_date_format ?? null;

    return {
        services: contract?.subject || texts?.services || null,
        'invoice.number': sample.number,
        'invoice.date': documentDate(sample.issuedAt, locale, format) || null,
        'period.start': documentDate(sample.periodStart, locale, format) || null,
        'period.end': documentDate(sample.periodEnd, locale, format) || null,
        'contract.name': contract?.name ?? null,
        'contract.number': contract?.number || null,
        'contract.date': contract ? documentDate(contract.started_at, locale, format) : null,
        'client.name': billedName(sample, locale),
        'profile.name': profile ? (locale === 'uk' ? profile.full_name : profile.full_name_en || profile.full_name) : null,
    };
}
