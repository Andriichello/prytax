import { describe, expect, it } from 'vitest';
import { fileNameValues, hasForbiddenCharacter, invoiceFileName, unknownFileNamePlaceholders } from '@/utils/invoiceFileName';

describe('invoiceFileName', () => {
    const profile = { full_name: 'Мирчук Микола Петрович', full_name_en: 'Mykola Myrchuk' };

    it('fills the template as the API does, in the language of the invoice', () => {
        const template = '{surname}_{name}_Invoice_{year}_{month}_{date} ({number})';

        expect(invoiceFileName(template, fileNameValues(profile, 'en', '2026-10-04', '2026-10-04', 'BL-2026-10-04-1')))
            .toBe('Myrchuk_Mykola_Invoice_2026_10_4 (BL-2026-10-04-1).pdf');
        expect(invoiceFileName('{name} {surname} {month}', fileNameValues(profile, 'uk', '2026-02-18', '2026-02-18', 'BL-1'))).toBe('Микола Мирчук 2.pdf');
        expect(invoiceFileName('{year_xx}{month_xx}{date_xx}', fileNameValues(profile, 'en', '2026-02-08', '2026-02-08', 'BL-1'))).toBe('260208.pdf');
    });

    it("takes the year and month from the period's last day, and the day from the issue date", () => {
        expect(invoiceFileName('{year}_{month}_{date} {year_xx}{month_xx}{date_xx}', fileNameValues(profile, 'en', '2025-12-31', '2026-01-05', 'BL-1')))
            .toBe('2025_12_5 251205.pdf');
    });

    it('takes the English name first name first, and the Ukrainian one, also for English without it, surname first', () => {
        const values = (english: string | null, locale: 'en' | 'uk') => fileNameValues({ full_name: 'Мирчук Микола Петрович', full_name_en: english }, locale, '2026-10-04', '2026-10-04', 'BL-1');

        expect(values('Mykola Petro Myrchuk', 'en')).toMatchObject({ name: 'Mykola', surname: 'Myrchuk' });
        expect(values('Mykola Myrchuk', 'uk')).toMatchObject({ name: 'Микола', surname: 'Мирчук' });
        expect(values(null, 'en')).toMatchObject({ name: 'Микола', surname: 'Мирчук' });
    });

    it('names the file by the number without a template, and cleans what a file name can’t have', () => {
        const values = fileNameValues(profile, 'en', '2026-10-04', '2026-10-04', 'BL/1');

        expect(invoiceFileName('', values)).toBe('BL-1.pdf');
        expect(invoiceFileName('  Invoice  {number}.pdf ', values)).toBe('Invoice BL-1.pdf');
    });

    it('finds the unknown placeholders and the forbidden characters', () => {
        expect(unknownFileNamePlaceholders('{client}_{year}_{client}')).toEqual(['client']);
        expect(hasForbiddenCharacter('Invoices/{year}')).toBe(true);
        expect(hasForbiddenCharacter('Invoice_{year}')).toBe(false);
    });
});
