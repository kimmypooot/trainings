<script setup>
import { computed } from 'vue';
import { seatFill } from '@/statusTone';

/**
 * Who is holding the seats on a run, drawn as one strip.
 *
 * The strip is the room: its full width is the capacity, each colour is the
 * people in one payment state, and what is left bare is what can still be sold.
 * It replaces six numeric columns that were mostly zeros, and it counts free
 * registrations as seats, which the old "Total / capacity" column did not: a
 * free run with ten people in it read "0 / 30".
 *
 * Walk-ins can take a run past its capacity, so the strip then scales to the
 * people rather than overflowing. The words below carry every figure; the
 * colours are never the only way to read it.
 */
const props = defineProps({
    paid: { type: Number, default: 0 },
    free: { type: Number, default: 0 },
    promissory: { type: Number, default: 0 },
    pending: { type: Number, default: 0 },
    /** The breakdown splits `pending` in two: proof waiting to be checked, and nothing sent yet. */
    forVerification: { type: Number, default: 0 },
    unpaid: { type: Number, default: 0 },
    /** Null for a run with no limit. */
    capacity: { type: Number, default: null },
    /** Only the strip, for a table row whose columns already print the figures. */
    barOnly: { type: Boolean, default: false },
});

const groups = computed(() =>
    [
        { key: 'paid', label: 'paid', count: props.paid, fill: seatFill.paid },
        { key: 'for_verification', label: 'for verification', count: props.forVerification, fill: seatFill.for_verification },
        { key: 'free', label: 'free', count: props.free, fill: seatFill.free },
        { key: 'promissory', label: 'promissory', count: props.promissory, fill: seatFill.promissory },
        { key: 'pending', label: 'pending payment', count: props.pending, fill: seatFill.pending },
        { key: 'unpaid', label: 'pending', count: props.unpaid, fill: seatFill.unpaid },
    ].filter((group) => group.count > 0)
);

const held = computed(() => groups.value.reduce((sum, group) => sum + group.count, 0));
const scale = computed(() => Math.max(props.capacity ?? 0, held.value, 1));
const over = computed(() => (props.capacity === null ? 0 : Math.max(0, held.value - props.capacity)));
</script>

<template>
    <div>
        <p v-if="!barOnly" class="text-sm text-csc-ink-muted">
            <slot name="heading">
                <span class="font-semibold text-csc-ink tabular-nums">{{ held }}</span>
                <template v-if="capacity !== null"> of {{ capacity }} seats taken</template>
                <template v-else> registered, no seat limit</template>
                <span v-if="over" class="font-semibold text-warning"> ({{ over }} over)</span>
            </slot>
        </p>

        <!-- Without a limit there is nothing to fill toward. -->
        <div v-if="capacity !== null" class="mt-1.5 flex h-2 gap-px overflow-hidden rounded-full bg-csc-line" aria-hidden="true">
            <span
                v-for="group in groups"
                :key="group.key"
                :class="group.fill"
                :style="{ width: `${(group.count / scale) * 100}%` }"
            />
        </div>

        <ul v-if="groups.length && !barOnly" class="mt-1.5 flex flex-wrap gap-x-3 gap-y-0.5 text-xs text-csc-ink-muted">
            <li v-for="group in groups" :key="group.key" class="inline-flex items-center gap-1.5">
                <span class="size-2 rounded-full" :class="group.fill" aria-hidden="true" />
                {{ group.count }} {{ group.label }}
            </li>
        </ul>
    </div>
</template>
