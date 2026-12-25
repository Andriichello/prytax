<script setup lang="ts">
import { computed } from 'vue';
import type { IncomeBookYear } from '@/api/types';
import Translated from '@/components/ui/Translated.vue';
import { t } from '@/i18n';
import { formatMoney } from '@/utils/money';

/**
 * The black band of Доходи (M-Books-Income, design.md §16.7): «Дохід з початку року» with the share of the limit, the
 * year's income, the bar with ticks at 80 and 90 %, and the group's limit with what is left of it. A year without tax
 * rules has no limit, so only its income shows.
 */
const { ytd, limit, group } = defineProps<{
    ytd: string;
    limit: IncomeBookYear['limit'];
    group: string | number;
}>();

const share = computed(() => Number(limit?.percent ?? 0));
</script>

<template>
    <section class="flex flex-col gap-2.5 rounded-card bg-panel p-4 text-white">
        <div class="flex items-baseline justify-between gap-3">
            <span class="text-12 font-semibold tracking-[0.04em] text-on-ink-3 uppercase">{{ t('accounting.books.incomeSinceStart') }}</span>
            <span v-if="limit" class="text-15 font-semibold whitespace-nowrap" :class="share >= 80 ? 'text-warning-on-ink' : ''">
                <Translated :text="t('accounting.books.ofLimit')"><template #percent><span class="num">{{ limit.percent }}</span></template></Translated>
            </span>
        </div>
        <span class="num text-26 font-bold">{{ formatMoney(ytd, 'UAH') }}</span>
        <div v-if="limit" class="relative h-2" role="progressbar" :aria-valuenow="Math.round(share)" aria-valuemin="0" aria-valuemax="100">
            <div class="flex h-full overflow-hidden rounded-full bg-divider-ink">
                <span :class="share >= 80 ? 'bg-warning-bar' : 'bg-bar-on-panel'" :style="{ width: `${Math.min(100, share)}%` }" />
            </div>
            <span class="absolute -top-0.75 left-[80%] h-3.5 w-0.5 bg-tick-on-ink" aria-hidden="true" />
            <span class="absolute -top-0.75 left-[90%] h-3.5 w-0.5 bg-tick-on-ink" aria-hidden="true" />
        </div>
        <div v-if="limit" class="flex justify-between gap-3 text-12 text-on-ink-3">
            <span>{{ t('accounting.books.groupLimit', { group }) }} <span class="num">{{ formatMoney(limit.cap.replace(/\.00$/, ''), 'UAH') }}</span></span>
            <span class="text-right">{{ t('accounting.books.left') }} <span class="num">{{ formatMoney(limit.left, 'UAH') }}</span></span>
        </div>
    </section>
</template>
