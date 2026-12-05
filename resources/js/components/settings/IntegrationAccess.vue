<script setup lang="ts">
import { computed, reactive } from 'vue';
import type { IntegrationState } from '@/api/types';
import AccordionGroup from '@/components/form/AccordionGroup.vue';
import ReadRow from '@/components/form/ReadRow.vue';
import SelectField from '@/components/form/SelectField.vue';
import SegmentedControl from '@/components/ui/SegmentedControl.vue';
import { useAccordion } from '@/composables/useAccordion';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import { t } from '@/i18n';
import { roleName } from '@/utils/statuses';

/**
 * Доступ of an integration (builds.md §7, §8), Claude's or the terminal's: the user it acts as (the one who turned it
 * on by default, or a user of the organization with their roles) and the ФОП it sees (all, new ones too, or the
 * chosen), read-only in its card and edited in the accordion's group. `save` sends the fields; the group closes once
 * they are saved.
 */
const { id, integration, users, saving = false, failure = null, actingUserLabel, actingUserHint, save } = defineProps<{
    /** The accordion's id of the group. */
    id: string;
    integration: IntegrationState;
    /** The organization's users, to choose from. */
    users: { id: number; name: string; roles: string[] }[] | null;
    saving?: boolean;
    /** The failure of the last save, while nothing else is busy. */
    failure?: string | null;
    actingUserLabel: string;
    actingUserHint: string;
    save: (fields: { acting_user_id: number | null; profile_ids: number[] | null }) => Promise<boolean>;
}>();

/** The «who turned it on» choice of the acting user, which the API stores as null. */
const ENABLER = 0;

const accordion = useAccordion();
const { profiles } = useCurrentProfile();

const form = reactive({ acting_user_id: ENABLER as number | null, mode: 'all' as 'all' | 'chosen', profile_ids: [] as number[] });
const MODES = computed(() => [
    { value: 'all' as const, label: t('settings.integrations.profilesAll') },
    { value: 'chosen' as const, label: t('settings.integrations.profilesChosen') },
]);

const userOptions = computed(() => [
    { value: ENABLER, label: t('settings.integrations.whoEnabled', { name: integration.enabled_by?.name ?? '—' }) },
    ...(users ?? []).map((user) => ({ value: user.id, label: `${user.name} · ${user.roles.map(roleName).join(', ')}` })),
]);

const actingUserText = computed(() => {
    const chosen = integration.acting_user_id;

    return chosen === null
        ? t('settings.integrations.whoEnabled', { name: integration.enabled_by?.name ?? '—' })
        : (userOptions.value.find((option) => option.value === chosen)?.label ?? integration.acting_user?.name ?? '—');
});

const profilesText = computed(() => (integration.profile_ids
    ? t('settings.integrations.profilesChosenCount', { count: integration.profile_ids.length })
    : t('settings.integrations.profilesAll')));

const noneChosen = computed(() => form.mode === 'chosen' && form.profile_ids.length === 0);
const error = computed(() => (noneChosen.value ? t('settings.integrations.noneChosen') : failure));

function open(): void {
    form.acting_user_id = integration.acting_user_id ?? ENABLER;
    form.mode = integration.profile_ids ? 'chosen' : 'all';
    form.profile_ids = [...(integration.profile_ids ?? [])];
}

function toggleProfile(profileId: number): void {
    form.profile_ids = form.profile_ids.includes(profileId) ? form.profile_ids.filter((item) => item !== profileId) : [...form.profile_ids, profileId];
}

async function saved(): Promise<void> {
    if (noneChosen.value) {
        return;
    }

    const done = await save({
        acting_user_id: form.acting_user_id === ENABLER ? null : form.acting_user_id,
        profile_ids: form.mode === 'chosen' ? form.profile_ids : null,
    });

    if (done) {
        accordion.open.value = null;
    }
}
</script>

<template>
    <AccordionGroup
        :id="id"
        :title="t('settings.integrations.accessGroup')"
        :saving="saving"
        :error="error"
        @open="open"
        @save="saved"
    >
        <ReadRow :label="actingUserLabel" :value="actingUserText" />
        <ReadRow :label="t('settings.integrations.profiles')" :value="profilesText" />
        <template #edit>
            <SelectField
                v-model="form.acting_user_id"
                :label="actingUserLabel"
                :options="userOptions"
                :hint="actingUserHint"
            />
            <div class="flex flex-col gap-1.5">
                <span class="text-13 font-medium text-ink-2">{{ t('settings.integrations.profiles') }}</span>
                <SegmentedControl v-model="form.mode" :label="t('settings.integrations.profiles')" :options="MODES" />
            </div>
            <div v-if="form.mode === 'chosen'" class="flex flex-col gap-1">
                <label v-for="item in profiles" :key="item.id" class="flex min-h-11 items-center gap-3">
                    <input type="checkbox" class="size-5 accent-accent" :checked="form.profile_ids.includes(item.id)" @change="toggleProfile(item.id)">
                    <span class="truncate text-15">{{ item.full_name }}</span>
                </label>
            </div>
        </template>
    </AccordionGroup>
</template>
