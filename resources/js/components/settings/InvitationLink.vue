<script setup lang="ts">
import { computed } from 'vue';
import { useRouter } from 'vue-router';
import { api } from '@/api/client';
import type { ApiResponse } from '@/api/types';
import CopyRow from '@/components/ui/CopyRow.vue';
import LoadState from '@/components/ui/LoadState.vue';
import PrimaryButton from '@/components/ui/PrimaryButton.vue';
import { useDesktopApp } from '@/composables/useDesktopApp';
import { useLoader } from '@/composables/useLoader';
import { t } from '@/i18n';

/**
 * An invitation, which no e-mail brings (builds.md §1.4), for the owner to hand over: its link to copy; or, in the
 * desktop app, whose pages open in its own window only, a button that opens it here, for the person to set their
 * password on this computer.
 */
const { userId } = defineProps<{ userId: number }>();

const router = useRouter();
const { isDesktopApp } = useDesktopApp();

const { data, error, loading, reload } = useLoader(async (signal) => {
    const [desktop, { data: link }] = await Promise.all([
        isDesktopApp(),
        api.get<ApiResponse<{ url: string }>>(`single/invitations/${userId}`, undefined, signal),
    ]);
    const { pathname, search } = new URL(link.url);

    return { desktop, path: pathname + search };
}, [() => userId]);

/** At the address, which the owner has PryTax open at: it's sure to lead here. */
const url = computed(() => window.location.origin + (data.value?.path ?? ''));
const onlyHere = /^(localhost|127\.0\.0\.1|\[::1\])$/.test(window.location.hostname);
</script>

<template>
    <LoadState :loading="loading && !data" :error="error" @retry="reload">
        <template v-if="data?.desktop">
            <p class="m-0 text-14 leading-normal text-ink-2">{{ t('settings.users.joinHereHint') }}</p>
            <PrimaryButton @click="router.push(data.path)">{{ t('settings.users.joinHere') }}</PrimaryButton>
        </template>
        <template v-else-if="data">
            <p class="m-0 text-14 leading-normal text-ink-2">{{ t('settings.users.linkHint') }}{{ onlyHere ? ` ${t('settings.users.linkOnlyHere')}` : '' }}</p>
            <div class="rounded-card border border-line bg-surface px-3.5">
                <CopyRow :label="t('settings.users.link')" :value="url" wrap class="[overflow-wrap:anywhere]" />
            </div>
        </template>
    </LoadState>
</template>
