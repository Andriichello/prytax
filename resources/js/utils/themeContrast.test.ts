import { describe, expect, it } from 'vitest';
import lightCss from '../../css/app.css?raw';
import darkCss from '../../css/theme-dark.css?raw';

/**
 * The colours of the themes, read from the stylesheets: what a person has to read needs 4.5:1 against what is under
 * it, and a mark or the edge of a control 3:1 (WCAG 2.2, 1.4.3 and 1.4.11).
 */
const tokensOf = (text: string): Record<string, string> => Object.fromEntries(
    [...text.matchAll(/--([a-z-]+color-[a-z0-9-]+|color-[a-z0-9-]+):\s*([^;]+);/g)].map((match) => [match[1] as string, match[2] as string]),
);

const light = tokensOf(lightCss);
const THEMES: Record<string, Record<string, string>> = { light, dark: { ...light, ...tokensOf(darkCss) } };

/** A token's colour, through `var(--…)`. */
function hex(theme: string, token: string): string {
    const value = THEMES[theme]?.[token] ?? '';
    const reference = value.match(/^var\(--([a-z0-9-]+)\)$/)?.[1];

    return reference ? hex(theme, reference) : value;
}

function luminance(color: string): number {
    const [red = 0, green = 0, blue = 0] = [1, 3, 5]
        .map((start) => parseInt(color.slice(start, start + 2), 16) / 255)
        .map((part) => (part <= 0.03928 ? part / 12.92 : ((part + 0.055) / 1.055) ** 2.4));

    return 0.2126 * red + 0.7152 * green + 0.0722 * blue;
}

function contrast(theme: string, one: string, other: string): number {
    const [first = 0, second = 0] = [one, other].map((token) => luminance(hex(theme, token))).sort((a, b) => b - a);

    return (first + 0.05) / (second + 0.05);
}

describe.each(['light', 'dark'])('texts of the %s theme', (theme) => {
    it.each([
        ['color-ink-3', 'color-surface'],
        ['color-ink-3', 'color-muted'],
        ['color-placeholder', 'color-surface'],
        ['color-on-ink-2', 'color-panel'],
        ['color-white', 'background-color-negative'],
        ['color-white', 'color-accent'],
    ])('%s reads on %s', (text, under) => {
        expect(contrast(theme, text, under)).toBeGreaterThanOrEqual(4.5);
    });
});

describe('marks and controls of the dark theme', () => {
    it.each([
        ['color-tick', 'color-muted'],
        ['color-tick-on-ink', 'color-divider-ink'],
        ['background-color-handle', 'color-surface'],
        ['background-color-switch-off', 'color-surface'],
        ['color-knob', 'background-color-handle'],
        ['color-knob', 'color-accent'],
    ])('%s stands out on %s', (mark, under) => {
        expect(contrast('dark', mark, under)).toBeGreaterThanOrEqual(3);
    });

    it('sets the chosen segment apart from its track', () => {
        expect(contrast('dark', 'color-segment', 'color-sunk')).toBeGreaterThanOrEqual(1.8);
    });
});
