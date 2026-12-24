<script setup>
/**
 * One participant's attendance for the day being marked.
 *
 * Fourth of the table/card set — see RosterActions for why the two layouts
 * share a component. The segments used to read P, L, A and E, which had to be
 * learned; attendance has a tab to itself now, so there is room for the words.
 */
defineProps({
    registration: { type: Object, required: true },
    day: { type: Number, required: true },
    dayLabel: { type: String, required: true },
    /** `[{ value, label, active }]` — `active` is the pressed segment's classes. */
    choices: { type: Array, required: true },
    durationDays: { type: Number, required: true },
    /** Whether this registration holds a place that can be marked at all. */
    markable: { type: Boolean, default: false },
});

defineEmits(['set', 'correct']);
</script>

<template>
    <div v-if="markable">
        <div
            class="grid grid-flow-col auto-cols-fr overflow-hidden rounded-lg border border-csc-line"
            role="group"
            :aria-label="`Attendance for ${registration.name} on ${dayLabel}`"
        >
            <button
                v-for="choice in choices"
                :key="choice.value"
                type="button"
                class="border-r border-csc-line px-2 py-2 text-xs font-semibold transition-colors duration-150 last:border-r-0 focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-csc-blue"
                :class="
                    registration.attendance[day]?.status === choice.value
                        ? choice.active
                        : 'bg-white text-csc-ink-muted hover:bg-csc-blue-tint hover:text-csc-blue'
                "
                :aria-pressed="registration.attendance[day]?.status === choice.value"
                @click="$emit('set', registration, day, choice.value)"
            >
                {{ choice.label }}
            </button>
        </div>

        <!--
            The running total doubles as the way into the other days —
            correcting one is occasional, so it opens on demand.
        -->
        <button
            v-if="durationDays > 1"
            type="button"
            class="mt-1 rounded py-1 text-xs text-csc-ink-subtle hover:text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            @click="$emit('correct', registration.id)"
        >
            {{ registration.credited_days }} of {{ durationDays }} days · all days
        </button>
    </div>

    <span v-else class="text-xs text-csc-ink-subtle">—</span>
</template>
