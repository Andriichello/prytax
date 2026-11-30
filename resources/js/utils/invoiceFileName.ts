import type { InvoiceLocale, Profile } from '@/api/types';

/**
 * The name of an invoice's PDF, as the API's InvoiceFileNamer gives it from its contract's template (design.md
 * §4.1), for the preview of the contract's form: the ФОП's name and surname in the invoice's language, the year,
 * month (1–12) and day (1–31) of its issue date, and its number.
 */

/** The placeholders a template may use, in the order the form offers them. */
export const FILE_NAME_PLACEHOLDERS = ['name', 'surname', 'year', 'month', 'date', 'number'] as const;

export type FileNamePlaceholder = (typeof FILE_NAME_PLACEHOLDERS)[number];

/** The longest name, without the extension. */
export const FILE_NAME_MAX_LENGTH = 150;

/** Characters, which a file name can't have. */
// eslint-disable-next-line no-control-regex
const FORBIDDEN = /[/\\:*?"<>|\u0000-\u001F\u007F]/g;

const PLACEHOLDER = /\{([a-z_]+)\}/g;

/**
 * The values of the placeholders: the ФОП's full name is written surname first («Мирчук Микола»), in English when
 * the invoice is and the English one is filled in.
 */
export function fileNameValues(
    profile: Pick<Profile, 'full_name' | 'full_name_en'> | null,
    locale: InvoiceLocale,
    issuedAt: string,
    number: string,
): Record<FileNamePlaceholder, string> {
    const fullName = (locale === 'uk' ? profile?.full_name : profile?.full_name_en || profile?.full_name) ?? '';
    const [surname = '', name = ''] = fullName.trim().split(/\s+/u);
    const [year = '', month = '', day = ''] = issuedAt.slice(0, 10).split('-');

    return { name, surname, year, month: String(Number(month)), date: String(Number(day)), number };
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
