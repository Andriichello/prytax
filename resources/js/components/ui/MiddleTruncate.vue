<script setup lang="ts">
import { computed } from 'vue';
import { splitTail } from '@/utils/text';

/**
 * A text on one line, which is cut in its middle, not at its end, when it doesn't fit: the end is where invoice
 * numbers («BL-2026-…-10-14-13») and file names differ. The whole text is its tooltip.
 */
const { text, tail = 6 } = defineProps<{
    text: string;
    /** How many characters of the end always show. */
    tail?: number;
}>();

const parts = computed(() => splitTail(text, tail));
</script>

<template>
    <span class="flex min-w-0 whitespace-pre" :title="text"><span class="overflow-hidden text-ellipsis">{{ parts.head }}</span><span class="shrink-0">{{ parts.tail }}</span></span>
</template>
