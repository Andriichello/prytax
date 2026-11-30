import { describe, expect, it } from 'vitest';
import { fileNameValues, hasForbiddenCharacter, invoiceFileName, unknownFileNamePlaceholders } from '@/utils/invoiceFileName';

describe('invoiceFileName', () => {
    const profile = { full_name: 'Мирчук Микола', full_name_en: 'Myrchuk Mykola' };

    it('fills the template as the API does, in the language of the invoice', () => {
        const template = '{surname}_{name}_Invoice_{year}_{month}_{date} ({number})';

        expect(invoiceFileName(template, fileNameValues(profile, 'en', '2026-10-04', 'BL-2026-10-04-1')))
            .toBe('Myrchuk_Mykola_Invoice_2026_10_4 (BL-2026-10-04-1).pdf');
        expect(invoiceFileName('{name} {surname} {month}', fileNameValues(profile, 'uk', '2026-02-18', 'BL-1'))).toBe('Микола Мирчук 2.pdf');
    });

    it('names the file by the number without a template, and cleans what a file name can’t have', () => {
        const values = fileNameValues(profile, 'en', '2026-10-04', 'BL/1');

        expect(invoiceFileName('', values)).toBe('BL-1.pdf');
        expect(invoiceFileName('  Invoice  {number}.pdf ', values)).toBe('Invoice BL-1.pdf');
    });

    it('finds the unknown placeholders and the forbidden characters', () => {
        expect(unknownFileNamePlaceholders('{client}_{year}_{client}')).toEqual(['client']);
        expect(hasForbiddenCharacter('Invoices/{year}')).toBe(true);
        expect(hasForbiddenCharacter('Invoice_{year}')).toBe(false);
    });
});
