import { describe, expect, it } from 'vitest';
import { splitFigures, splitTail } from '@/utils/text';

describe('splitFigures', () => {
    it('sets an invoice number with the client\'s abbreviation as one figure', () => {
        expect(splitFigures('Інвойс BL-2026-08-31-11 прострочено')).toEqual([
            { text: 'Інвойс ', figure: false },
            { text: 'BL-2026-08-31-11', figure: true },
            { text: ' прострочено', figure: false },
        ]);
    });

    it('sets an invoice number without the abbreviation as one figure', () => {
        expect(splitFigures('Інвойс 2026-08-31-11')).toEqual([
            { text: 'Інвойс ', figure: false },
            { text: '2026-08-31-11', figure: true },
        ]);
    });
});

describe('splitTail', () => {
    it('keeps the end of a number, where the numbers of a client differ', () => {
        expect(splitTail('BL-2026-10-14-13', 6)).toEqual({ head: 'BL-2026-10', tail: '-14-13' });
    });

    it('doesn\'t cut a number of the end in two', () => {
        expect(splitTail('NW-2026-09-30-4', 6)).toEqual({ head: 'NW-2026-', tail: '09-30-4' });
    });

    it('keeps the whole of a text shorter than its end', () => {
        expect(splitTail('№ 7', 6)).toEqual({ head: '', tail: '№ 7' });
    });
});
