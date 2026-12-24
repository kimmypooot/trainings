<script setup>
import { useId } from 'vue';

/**
 * One section of a long form: what it is on the left, its fields on the right.
 *
 * Shared by the three profile forms. The heading column is what lets somebody
 * scan twenty-odd fields for the part they came to change; it stacks above the
 * fields until there is width for both.
 *
 * Not an AppCard, which clips its contents: the agency picker's list has to
 * hang past the section's edge.
 *
 * The scroll margin keeps a field reached by Tab clear of the sticky save bar.
 */
defineProps({
    title: { type: String, required: true },
    description: { type: String, default: null },
});

const headingId = useId();
</script>

<template>
    <section
        role="group"
        :aria-labelledby="headingId"
        class="rounded-xl border border-csc-line bg-white p-5 shadow-sm focus:outline-none sm:p-6 lg:grid lg:grid-cols-[13rem_minmax(0,1fr)] lg:gap-8 lg:p-8"
    >
        <div class="mb-5 lg:mb-0">
            <h2 :id="headingId" class="text-base font-semibold tracking-tight text-csc-blue sm:text-lg">{{ title }}</h2>
            <p v-if="description" class="mt-1 text-sm leading-relaxed text-csc-ink-subtle">{{ description }}</p>
            <slot name="status" />
        </div>
        <div class="min-w-0 [&_:where(input,select,textarea,button)]:scroll-mb-40">
            <slot />
        </div>
    </section>
</template>
