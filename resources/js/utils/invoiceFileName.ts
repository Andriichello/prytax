import type { InvoiceLocale, Profile } from '@/api/types';

/**
 * The name of an invoice's PDF, as the API's InvoiceFileNamer gives it from its contract's template (design.md
 * §4.1), for the preview of the contract's form: the ФОП's name and surname in the invoice's language, the year and
 * month (1–12) of the last day of its period, the day (1–31) of its issue date, each also in two digits (`25`, `02`,
 * `08`), and its number.
 */

/** The placeholders a template may use, in the order the form offers them. */
export const FILE_NAME_PLACEHOLDERS = ['name', 'surname', 'year', 'year_xx', 'month', 'month_xx', 'date', 'date_xx', 'number'] as const;

export type FileNamePlaceholder = (typeof FILE_NAME_PLACEHOLDERS)[number];

/** The longest name, without the extension. */
export const FILE_NAME_MAX_LENGTH = 150;

/** Characters, which a file name can't have. */
// eslint-disable-next-line no-control-regex
const FORBIDDEN = /[/\\:*?"<>|\u0000-\u001F\u007F]/g;

const PLACEHOLDER = /\{([a-z_]+)\}/g;

/**
 * The first name and the surname of a full name, as the API's InvoiceFileNamer::nameAndSurname splits it: one written
 * surname first (the Ukrainian one) has them as its first two words, one written first name first (the English one)
 * as its first and last.
 */
function nameAndSurname(fullName: string, surnameFirst: boolean): [string, string] {
    const words = fullName.trim().split(/\s+/u).filter(Boolean);

    if (surnameFirst) {
        return [words[1] ?? '', words[0] ?? ''];
    }

    return [words[0] ?? '', words.length > 1 ? words[words.length - 1]! : ''];
}

/**
 * The values of the placeholders: the ФОП's name in the invoice's language, the English one when the invoice is
 * English and it is filled in, else the Ukrainian one; the year and month of the period's last day, so a December
 * issued in January is still December; the day of the issue date.
 */
export function fileNameValues(
    profile: Pick<Profile, 'full_name' | 'full_name_en'> | null,
    locale: InvoiceLocale,
    periodEnd: string,
    issuedAt: string,
    number: string,
): Record<FileNamePlaceholder, string> {
    const english = locale !== 'uk' && Boolean(profile?.full_name_en?.trim());
    const [name, surname] = nameAndSurname((english ? profile?.full_name_en : profile?.full_name) ?? '', !english);
    const [year = '', month = ''] = periodEnd.slice(0, 10).split('-');
    const day = issuedAt.slice(8, 10);

    return {
        name,
        surname,
        year,
        year_xx: year.slice(-2),
        month: String(Number(month)),
        month_xx: month,
        date: String(Number(day)),
        date_xx: day,
        number,
    };
}

/** The placeholders of the template, which aren't in the whitelist. */
export function unknownFileNamePlaceholders(template: string): string[] {
    const names = [...template.matchAll(PLACEHOLDER)].map((match) => match[1]!);

    return [...new Set(names.filter((name) => !(FILE_NAME_PLACEHOLDERS as readonly string[]).includes(name)))];
}

/** Whether the template has a character, which a file name can't have. */
export const hasForbiddenCharacter = (template: string): boolean => new RegExp(FORBIDDEN.source).test(template);

/** Make a file name of the text as the API does: forbidden characters become dashes, spaces collapse, `.pdf` drops. */
function clean(name: string): string {
    const cleaned = name.replace(FORBIDDEN, '-').replace(/\s+/gu, ' ').trim().replace(/\.pdf$/i, '');

    return [...cleaned.replace(/^[ .]+|[ .]+$/g, '')].slice(0, FILE_NAME_MAX_LENGTH).join('').replace(/^[ .]+|[ .]+$/g, '');
}

/**
 * The file name, with its extension, of the template filled with the values; the number, when there is no template
 * or it leaves nothing.
 */
export function invoiceFileName(template: string, values: Record<FileNamePlaceholder, string>): string {
    const name = template.trim()
        ? clean(template.replace(PLACEHOLDER, (match, key: string) => values[key as FileNamePlaceholder] ?? match))
        : '';

    return `${name || clean(values.number) || 'invoice'}.pdf`;
}
