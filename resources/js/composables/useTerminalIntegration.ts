import { ref } from 'vue';
import { api } from '@/api/client';
import type { ApiResponse, TerminalIntegration } from '@/api/types';
import { useLoader } from '@/composables/useLoader';

const URL = 'organization/integrations/terminal';

/** What the terminal's card is busy with. */
export type TerminalAction = 'switch' | 'writes' | 'access';

/**
 * The organization's terminal integration (builds.md §8), for its card on Інтеграції: its state, and turning it on and
 * off, allowing changes and configuring it (`PUT`). It runs inside the app, so it has no key or connection.
 */
export function useTerminalIntegration() {
    const { data: integration, error, loading, reload } = useLoader(
        async (signal) => (await api.get<ApiResponse<TerminalIntegration>>(URL, undefined, signal)).data,
        [],
    );
    const busy = ref<TerminalAction | null>(null);
    const failure = ref<unknown>(null);

    /** Turn it on or off, allow changes or not, or change its acting user and ФОП. */
    async function configure(fields: { enabled?: boolean; writes?: boolean; acting_user_id?: number | null; profile_ids?: number[] | null }): Promise<boolean> {
        busy.value = fields.enabled !== undefined ? 'switch' : fields.writes !== undefined ? 'writes' : 'access';
        failure.value = null;

        try {
            await api.put(URL, fields);
            await reload();

            return true;
        } catch (caught) {
            failure.value = caught;

            return false;
        } finally {
            busy.value = null;
        }
    }

    return { integration, error, loading, reload, busy, failure, configure };
}
