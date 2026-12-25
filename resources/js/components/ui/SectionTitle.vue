<script setup lang="ts">
/**
 * The caption of a section, one style everywhere (design.md §16.6, rule 1): 13 px semibold uppercase in a muted
 * colour, with an optional note on the right (the `aside` slot), and no rule after it. A note that doesn't fit
 * beside it goes under it, and an action there (44 px high, for a thumb) doesn't make the row higher than a caption.
 */
const { as = 'h2' } = defineProps<{ as?: 'h2' | 'h3' | 'span' }>();
</script>

<template>
    <div class="flex flex-wrap items-baseline justify-between gap-x-2 gap-y-0.5 px-0.5">
        <component :is="as" class="m-0 text-13 font-semibold tracking-[0.04em] whitespace-nowrap text-ink-3 uppercase">
            <slot />
        </component>
        <span v-if="$slots.aside" class="text-13 text-ink-3 *:[.min-h-11]:-my-3.5"><slot name="aside" /></span>
    </div>
</template>
