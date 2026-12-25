<script setup lang="ts">
import { computed } from 'vue';
import Icon from '@/components/ui/Icon.vue';
import { useCurrentProfile } from '@/composables/useCurrentProfile';
import { t } from '@/i18n';
import { currentQuarter, dateParts } from '@/utils/dates';

/**
 * The year of Книги обліку and Комісії: a pill in the page's header («🗓 2026 ⌄») over the phone's own picker, from
 * `from`, or the profile's first year (at most six back), to now.
 */
const { from = undefined } = defineProps<{ from?: number }>();

const year = defineModel<number>({ required: true });

const { profile } = useCurrentProfile();

const years = computed(() => {
    const now = currentQuarter().year;
    const created = profile.value?.created_at ? dateParts(profile.value.created_at).year : now;
    const registered = profile.value?.registered_at ? dateParts(profile.value.registered_at).year : now;
    const first = from ?? Math.max(now - 6, Math.min(created, registered, year.value));
    const last = Math.max(now, year.value);

    return Array.from({ length: last - first + 1 }, (_, index) => last - index);
});
</script>

<template>
    <label class="relative flex h-11 shrink-0 items-center gap-1.5 rounded-full border border-line-input bg-surface pr-3 pl-3.5 text-15 font-medium">
        <Icon name="calendar" :size="18" />
        <span class="num">{{ year }}</span>
        <Icon name="chevronDown" :size="16" class="text-ink-3" />
        <select v-model.number="year" :aria-label="t('core.common.year')" class="absolute inset-0 cursor-pointer appearance-none opacity-0">
            <option v-for="value in years" :key="value" :value="value">{{ value }}</option>
        </select>
    </label>
</template>
