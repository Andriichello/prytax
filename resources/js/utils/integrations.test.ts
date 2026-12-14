import { afterEach, describe, expect, it, vi } from 'vitest';
import type { ClaudeIntegration, TerminalIntegration } from '@/api/types';
import { setLocale } from '@/i18n';
import { clientName, connectedLine, lastRunLine, nearMoment, probeText, showsTerminal, switchedLine, terminalCommand, writesLine } from '@/utils/integrations';

const integration = (fields: Partial<ClaudeIntegration>): ClaudeIntegration => ({
    kind: 'claude', enabled: false, enabled_at: null, enabled_by: null, disabled_at: null, disabled_by: null,
    acting_user_id: null, acting_user: null, profile_ids: null, writes_enabled: false, writes_enabled_at: null, writes_enabled_by: null,
    key_hint: null, key_created_at: null,
    last_connected_at: null, last_client: null, last_used_at: null, last_tool: null, context: 'desktop', probe_available: true,
    ...fields,
});

describe('clientName', () => {
    it('names Claude Code and Claude Desktop by their clients, and any other by its own name', () => {
        expect(clientName({ name: 'claude-code', version: '2.1.316' })).toBe('Claude Code');
        expect(clientName({ name: 'claude-ai', version: '0.9.0' })).toBe('Claude Desktop');
        expect(clientName({ name: 'prytax-starter' })).toBe('prytax-starter');
    });
});

describe('nearMoment', () => {
    afterEach(() => {
        vi.useRealTimers();
        setLocale('uk');
    });

    it('lowers a word for the day, and leaves a date as its language writes it', () => {
        vi.useFakeTimers();
        vi.setSystemTime(new Date('2026-12-14T10:00:00Z'));

        expect(nearMoment('2026-12-13T20:41:00Z')).toBe('вчора 22:41');

        setLocale('en');
        expect(nearMoment('2026-12-13T20:41:00Z')).toBe('yesterday 22:41');
        expect(nearMoment('2026-12-05T19:14:00Z')).toMatch(/^5 December 21:14$/);
    });
});

describe('switchedLine', () => {
    it('tells who turned it on and when, or nothing before anyone did', () => {
        const on = integration({ enabled: true, enabled_at: '2026-10-31T20:40:00Z', enabled_by: { id: 1, name: 'Олена Коваленко', email: 'olena@example.com' } });

        expect(switchedLine(on)).toBe('Увімкнено 31.10.2026, 22:40 · Олена Коваленко');
        expect(switchedLine(integration({}))).toBeNull();
    });
});

describe('writesLine', () => {
    it('tells who allowed changes and when, or nothing while Claude only reads', () => {
        const allowed = integration({
            enabled: true, writes_enabled: true, writes_enabled_at: '2026-10-31T21:55:00Z',
            writes_enabled_by: { id: 1, name: 'Олена Коваленко', email: 'olena@example.com' },
        });

        expect(writesLine(allowed)).toBe('Зміни дозволено 31.10.2026, 23:55 · Олена Коваленко');
        expect(writesLine(integration({ enabled: true }))).toBeNull();
    });
});

describe('connectedLine', () => {
    it('tells that Claude never connected', () => {
        expect(connectedLine(integration({}))).toBe('Claude ще не підключався.');
    });
});

describe('probeText', () => {
    it('tells a config with this key from one with another', () => {
        expect(probeText('current')).toBe('налаштовано з цим ключем');
        expect(probeText('other_key')).toBe('налаштовано з іншим ключем — вставте підключення знову');
    });
});

const terminal = (fields: Partial<TerminalIntegration>): TerminalIntegration => ({
    kind: 'terminal', enabled: false, enabled_at: null, enabled_by: null, disabled_at: null, disabled_by: null,
    acting_user_id: null, acting_user: null, profile_ids: null, writes_enabled: false, writes_enabled_at: null, writes_enabled_by: null,
    last_used_at: null, last_tool: null, context: 'docker',
    ...fields,
});

describe('the terminal', () => {
    it('is shown wherever PryTax runs but in the desktop app', () => {
        expect(showsTerminal('docker')).toBe(true);
        expect(showsTerminal('local')).toBe(true);
        expect(showsTerminal('server')).toBe(true);
        expect(showsTerminal('desktop')).toBe(false);
    });

    it('is run by ./start beside the Docker app, by artisan elsewhere', () => {
        expect(terminalCommand('docker')).toBe('./start terminal');
        expect(terminalCommand('local')).toBe('php artisan prytax:terminal');
    });

    it('tells when and with which command it was last run, or that it never was', () => {
        expect(lastRunLine(terminal({}))).toBe('Термінал ще не запускали.');
        expect(lastRunLine(terminal({ last_used_at: '2020-03-02T08:05:00Z', last_tool: 'prytax:declaration' })))
            .toMatch(/^Останній запуск: prytax:declaration, .+ 10:05$/);
    });

    it('tells who turned it on and allowed changes, as Claude\'s card does', () => {
        const by = { id: 1, name: 'Олена Коваленко', email: 'olena@example.com' };
        const on = terminal({ enabled: true, enabled_at: '2026-12-05T10:00:00Z', enabled_by: by, writes_enabled: true, writes_enabled_at: '2026-12-05T10:05:00Z', writes_enabled_by: by });

        expect(switchedLine(on)).toBe('Увімкнено 05.12.2026, 12:00 · Олена Коваленко');
        expect(writesLine(on)).toBe('Зміни дозволено 05.12.2026, 12:05 · Олена Коваленко');
    });
});
