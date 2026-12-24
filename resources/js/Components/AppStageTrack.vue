<script setup>
import { computed } from 'vue';
import AppIcon from '@/Components/AppIcon.vue';

/**
 * Where a claim has got to, along stages that only ever run forwards.
 *
 * Refunds and physical receipts each drew their own version of this, on both
 * the staff and the participant side. The server says which stages have been
 * reached; the furthest one is where the claim is now, unless it is the last,
 * in which case there is nothing left to wait for and it counts as done.
 *
 * Down the page where the track is narrow, across it where it has room. Its own
 * width decides, not the window's: a tablet with the sidebar open leaves less
 * space than the window suggests, and the names printed over one another.
 */
const props = defineProps({
    /** `[{ label, reached }]`, in pipeline order. */
    stages: { type: Array, required: true },
    ariaLabel: { type: String, required: true },
});

const steps = computed(() => {
    const furthest = props.stages.reduce((last, stage, index) => (stage.reached ? index : last), -1);

    return props.stages.map((stage, index) => ({
        label: stage.label,
        state:
            index < furthest || (index === furthest && index === props.stages.length - 1)
                ? 'done'
                : index === furthest
                  ? 'current'
                  : 'upcoming',
    }));
});
</script>

<template>
    <div class="@container">
        <ol class="flex flex-col @2xl:flex-row" :aria-label="ariaLabel">
            <li
                v-for="(step, index) in steps"
                :key="step.label"
                class="relative flex min-w-0 flex-1 items-start gap-2.5 pb-3 last:pb-0 @2xl:flex-col @2xl:gap-1.5 @2xl:pr-3 @2xl:pb-0"
                :aria-current="step.state === 'current' ? 'step' : undefined"
            >
                <!-- The run to the next stage, filled once this one is behind it. -->
                <span
                    v-if="index < steps.length - 1"
                    class="absolute top-5 bottom-0 left-2.5 w-0.5 -translate-x-1/2 @2xl:top-2.5 @2xl:right-0 @2xl:bottom-auto @2xl:left-5 @2xl:h-0.5 @2xl:w-auto @2xl:translate-x-0 @2xl:-translate-y-1/2"
                    :class="step.state === 'done' ? 'bg-success' : 'bg-csc-line'"
                    aria-hidden="true"
                />
                <span
                    class="relative grid size-5 shrink-0 place-items-center rounded-full"
                    :class="{
                        'bg-success text-white': step.state === 'done',
                        'border-[5px] border-csc-blue bg-white': step.state === 'current',
                        'border-2 border-csc-line bg-white': step.state === 'upcoming',
                    }"
                    aria-hidden="true"
                >
                    <AppIcon v-if="step.state === 'done'" name="check" class="size-3" />
                </span>
                <span
                    class="text-xs"
                    :class="step.state === 'upcoming' ? 'text-csc-ink-subtle' : 'font-semibold text-csc-ink'"
                >
                    {{ step.label }}
                    <span v-if="step.state === 'done'" class="sr-only">(done)</span>
                </span>
            </li>
        </ol>
    </div>
</template>
