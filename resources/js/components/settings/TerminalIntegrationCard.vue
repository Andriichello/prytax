<script setup lang="ts">
import { computed, ref } from 'vue';
import SwitchCard from '@/components/form/SwitchCard.vue';
import IntegrationAccess from '@/components/settings/IntegrationAccess.vue';
import ConfirmSheet from '@/components/ui/ConfirmSheet.vue';
import Icon from '@/components/ui/Icon.vue';
import { useAccordion } from '@/composables/useAccordion';
import { useTerminalIntegration } from '@/composables/useTerminalIntegration';
import { t } from '@/i18n';
import { errorMessage } from '@/utils/errors';
import { lastRunLine, showsTerminal, switchedLine, terminalCommand, writesLine } from '@/utils/integrations';

/**
 * The terminal's card on Інтеграції (builds.md §8), under Claude's, as Claude's: what it is, the switch (off by
 * default; turning it off asks), who turned it on and when; while it's on, «Дозволити зміни» (asks when turned on; who
 * and when), Доступ (the user it acts as, the ФОП it sees), when and with which command it was last run, and how to
 * run it. Not in the desktop app, which has no terminal.
 */
const { users } = defineProps<{
    /** The organization's users, to choose the acting one from. */
    users: { id: number; name: string; roles: string[] }[] | null;
}>();

const accordion = useAccordion();
const { integration, busy, failure, configure } = useTerminalIntegration();

const failureText = computed(() => (failure.value ? errorMessage(failure.value) : null));
const switched = computed(() => (integration.value ? switchedLine(integration.value) : null));
const writes = computed(() => (integration.value ? writesLine(integration.value) : null));
const command = computed(() => (integration.value ? terminalCommand(integration.value.context) : ''));

/* The switch: on at once, off after asking */
const disableOpen = ref(false);

async function switchTo(enabled: boolean): Promise<void> {
    if (enabled) {
        await configure({ enabled: true });

        return;
    }

    disableOpen.value = true;
}

async function disableConfirmed(): Promise<void> {
    if (await configure({ enabled: false })) {
        disableOpen.value = false;
    }
}

/* Changes: allowed after asking, taken back at once */
const writesOpen = ref(false);

async function writesTo(allowed: boolean): Promise<void> {
    if (allowed) {
        writesOpen.value = true;

        return;
    }

    await configure({ writes: false });
}

async function writesConfirmed(): Promise<void> {
    if (await configure({ writes: true })) {
        writesOpen.value = false;
    }
}
</script>

<template>
    <template v-if="integration && showsTerminal(integration.context)">
        <section :aria-label="t('settings.integrations.terminal.title')" class="flex flex-col gap-3 rounded-card border border-line bg-surface px-4 pt-3 pb-4">
            <div class="flex min-h-10 items-center justify-between gap-3">
                <h2 class="m-0 flex items-center gap-2.5 text-16 font-semibold">
                    <Icon name="monitor" :size="22" />
                    {{ t('settings.integrations.terminal.title') }}
                </h2>
                <span class="text-13 font-medium" :class="integration.enabled ? 'text-positive' : 'text-ink-3'">
                    {{ integration.enabled ? t('settings.integrations.on') : t('settings.integrations.off') }}
                </span>
            </div>
            <p class="m-0 text-14 leading-[1.45] text-ink-2">{{ t('settings.integrations.terminal.about') }}</p>
            <SwitchCard
                :model-value="integration.enabled"
                :title="t('settings.integrations.terminal.enable')"
                :sub="t('settings.integrations.terminal.offByDefault')"
                :disabled="busy !== null"
                @update:model-value="switchTo"
            />
            <p v-if="switched" class="m-0 text-13 text-ink-3">{{ switched }}</p>
            <template v-if="integration.enabled">
                <SwitchCard
                    :model-value="integration.writes_enabled"
                    :title="t('settings.integrations.writes')"
                    :sub="t('settings.integrations.terminal.writesHint')"
                    :disabled="busy !== null"
                    @update:model-value="writesTo"
                />
                <p v-if="writes" class="m-0 text-13 text-ink-3">{{ writes }}</p>
            </template>
            <p v-if="failureText && busy === null && !accordion.open.value" class="m-0 text-14 text-negative" role="alert">{{ failureText }}</p>
        </section>

        <template v-if="integration.enabled">
            <IntegrationAccess
                id="terminal-access"
                :integration="integration"
                :users="users"
                :saving="busy === 'access'"
                :failure="busy === null ? failureText : null"
                :acting-user-label="t('settings.integrations.terminal.actingUser')"
                :acting-user-hint="t('settings.integrations.terminal.actingUserHint')"
                :save="configure"
            />

            <section :aria-label="t('settings.integrations.terminal.run')" class="flex flex-col gap-2.5 rounded-card border border-line bg-surface px-4 pt-3 pb-4">
                <h2 class="m-0 flex min-h-10 items-center text-16 font-semibold">{{ t('settings.integrations.terminal.run') }}</h2>
                <pre class="m-0 overflow-auto rounded-card border border-line bg-paper p-3 font-mono text-13 leading-relaxed select-all">{{ command }}</pre>
                <p class="m-0 text-13 leading-[1.45] text-ink-3">
                    {{ integration.context === 'server' ? t('settings.integrations.terminal.runServerHint') : t('settings.integrations.terminal.runHint') }}
                </p>
                <p class="m-0 text-15">{{ lastRunLine(integration) }}</p>
            </section>
        </template>

        <ConfirmSheet
            v-model:open="disableOpen"
            :title="t('settings.integrations.terminal.disableTitle')"
            :confirm-label="t('settings.integrations.terminal.disable')"
            destructive
            :busy="busy === 'switch'"
            :error="disableOpen ? failureText : null"
            @confirm="disableConfirmed"
        >
            <p class="m-0">{{ t('settings.integrations.terminal.disableText') }}</p>
        </ConfirmSheet>
        <ConfirmSheet
            v-model:open="writesOpen"
            :title="t('settings.integrations.terminal.writesTitle')"
            :confirm-label="t('settings.integrations.allowWrites')"
            :busy="busy === 'writes'"
            :error="writesOpen ? failureText : null"
            @confirm="writesConfirmed"
        >
            <p class="m-0">{{ t('settings.integrations.terminal.writesText', { name: integration.acting_user?.name ?? '—' }) }}</p>
        </ConfirmSheet>
    </template>
</template>
