import type { ClaudeIntegration, ClaudeProbeStatus, IntegrationContext, IntegrationState, TerminalIntegration } from '@/api/types';
import { t } from '@/i18n';
import { kyivFullDate, kyivTime, relativeDay } from '@/utils/backups';

/** Claude's client, by the name it introduced itself with: Claude Code, Claude Desktop, or its own. */
export function clientName(client: ClaudeIntegration['last_client']): string {
    switch (client?.name) {
        case 'claude-code':
            return 'Claude Code';
        case 'claude-ai':
            return 'Claude Desktop';
        default:
            return client?.name || 'Claude';
    }
}

/** «вчора 22:41»: when something happened, near today; a word for the day lowered, a date as its language writes it. */
export function nearMoment(timestamp: string | null | undefined): string {
    const day = relativeDay(timestamp);
    const words = [t('settings.backups.today'), t('settings.backups.yesterday'), t('settings.backups.tomorrow')];

    return `${words.includes(day) ? day.toLocaleLowerCase() : day} ${kyivTime(timestamp)}`;
}

/** Who turned the integration on or off, and when, or null before anyone did. */
export function switchedLine(integration: IntegrationState): string | null {
    const [at, by] = integration.enabled ? [integration.enabled_at, integration.enabled_by] : [integration.disabled_at, integration.disabled_by];

    if (!at) {
        return null;
    }

    const values = { date: kyivFullDate(at), time: kyivTime(at), name: by?.name ?? '—' };

    return integration.enabled ? t('settings.integrations.enabledLine', values) : t('settings.integrations.disabledLine', values);
}

/** Who allowed the integration to change data, and when, or null while it only reads. */
export function writesLine(integration: IntegrationState): string | null {
    const at = integration.writes_enabled_at;

    return integration.writes_enabled && at
        ? t('settings.integrations.writesLine', { date: kyivFullDate(at), time: kyivTime(at), name: integration.writes_enabled_by?.name ?? '—' })
        : null;
}

/** What Claude last did: its connection (client, version, when), or that it never connected. */
export function connectedLine(integration: ClaudeIntegration): string {
    return integration.last_connected_at
        ? t('settings.integrations.connected', {
            client: clientName(integration.last_client),
            version: integration.last_client?.version ?? '',
            when: nearMoment(integration.last_connected_at),
        }).replace('  ', ' ')
        : t('settings.integrations.neverConnected');
}

/** What a Claude client's config on this computer holds of PryTax's server. */
export function probeText(status: ClaudeProbeStatus): string {
    switch (status) {
        case 'current':
            return t('settings.integrations.probeCurrent');
        case 'other_key':
            return t('settings.integrations.probeOtherKey');
        case 'no_key':
            return t('settings.integrations.probeNoKey');
        case 'none':
            return t('settings.integrations.probeNone');
        default:
            return t('settings.integrations.probeNoConfig');
    }
}

/** Whether the terminal's card is shown: not in the desktop app, which has no terminal of its own. */
export function showsTerminal(context: IntegrationContext): boolean {
    return context !== 'desktop';
}

/** How the terminal is started where PryTax runs: `./start terminal` beside the Docker app, artisan elsewhere. */
export function terminalCommand(context: IntegrationContext): string {
    return context === 'docker' ? './start terminal' : 'php artisan prytax:terminal';
}

/** When the terminal was last run, and with which command, or that it never was. */
export function lastRunLine(integration: TerminalIntegration): string {
    return integration.last_used_at
        ? t('settings.integrations.terminal.lastRun', { command: integration.last_tool ?? '', when: nearMoment(integration.last_used_at) })
        : t('settings.integrations.terminal.neverRun');
}
