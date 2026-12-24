<script setup>
import { computed } from 'vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppStageTrack from '@/Components/AppStageTrack.vue';

/**
 * One request in a staff queue: what was asked on the left, what the office
 * does about it on the right.
 *
 * The request, agency and physical-OR queues are the same job on three
 * screens, so they share the shape the refund queue settled on. The rail is
 * omitted when the `aside` slot is: a settled request has no decision left.
 */
const props = defineProps({
    title: { type: String, required: true },
    subtitle: { type: String, default: null },
    status: { type: String, required: true },
    statusLabel: { type: String, default: null },
    /** `[{ label, reached }]` in order, for a request that moves through stages. */
    stages: { type: Array, default: null },
});

const reached = computed(() => (props.stages ?? []).filter((stage) => stage.reached).length);
const next = computed(() => props.stages?.[reached.value]?.label ?? null);
</script>

<template>
    <li
        class="overflow-hidden rounded-xl border border-csc-line bg-white shadow-sm"
        :class="$slots.aside ? 'lg:grid lg:grid-cols-[minmax(0,1fr)_18rem]' : ''"
    >
        <div class="min-w-0 p-5 sm:p-6">
            <div class="flex gap-4">
                <slot name="lead" />
                <!-- The badge sits above the title on a phone: the longest stage names leave it no room beside. -->
                <div class="flex min-w-0 flex-1 flex-col-reverse items-start gap-2 sm:flex-row sm:justify-between sm:gap-3">
                    <div class="min-w-0 wrap-anywhere">
                        <h3 class="font-semibold text-csc-ink">{{ title }}</h3>
                        <p v-if="subtitle" class="mt-0.5 text-sm text-csc-ink-muted">{{ subtitle }}</p>
                        <p v-if="$slots.meta" class="mt-0.5 text-xs text-csc-ink-subtle">
                            <slot name="meta" />
                        </p>
                    </div>
                    <AppBadge :status="status" :label="statusLabel" class="shrink-0" />
                </div>
            </div>

            <slot />

            <!--
                Beside the sidebar and the rail, seven stage names need a wide
                window. Under that they ran into each other, so the same position
                is said in one line instead.
            -->
            <template v-if="stages">
                <AppStageTrack :stages="stages" :aria-label="`Progress of ${title}`" class="mt-5 max-xl:hidden" />
                <div class="mt-5 xl:hidden">
                    <div class="flex gap-1" aria-hidden="true">
                        <span
                            v-for="stage in stages"
                            :key="stage.label"
                            class="h-1.5 flex-1 rounded-full"
                            :class="stage.reached ? 'bg-csc-blue' : 'bg-csc-line'"
                        />
                    </div>
                    <p class="mt-1.5 text-xs text-csc-ink-subtle">
                        Step {{ reached }} of {{ stages.length }}<template v-if="next">, next: {{ next }}</template>
                    </p>
                </div>
            </template>

            <slot name="after" />
        </div>

        <div
            v-if="$slots.aside"
            class="flex flex-col gap-4 border-t border-csc-line bg-csc-blue-tint/40 p-5 text-sm wrap-anywhere sm:p-6 lg:border-t-0 lg:border-l"
        >
            <slot name="aside" />
            <!-- Side by side where the rail runs the full width, stacked where it is a column. -->
            <div v-if="$slots.actions" class="flex flex-col gap-2 sm:flex-row sm:flex-wrap lg:flex-col">
                <slot name="actions" />
            </div>
        </div>
    </li>
</template>
