<script setup>
/**
 * One row of the Field Office Breakdown for a screen too narrow for its
 * columns: the head count, the strip, and only the figures that are not zero.
 */
import AppSeatStrip from '@/Components/AppSeatStrip.vue';

defineProps({
    counts: { type: Object, required: true },
    /** A training's slots, null for no limit. Left out where there are none to speak of. */
    slots: { type: Number, default: undefined },
    /** What a full strip stands for when there are no slots: the busiest office, so lengths compare. Its own total otherwise. */
    scale: { type: Number, default: undefined },
});
</script>

<template>
    <div>
        <AppSeatStrip
            :paid="counts.paid"
            :for-verification="counts.for_verification"
            :promissory="counts.promissory"
            :unpaid="counts.unpaid"
            :free="counts.free"
            :capacity="slots === undefined ? (scale ?? counts.total) : slots"
        >
            <template #heading>
                <span class="font-semibold text-csc-ink tabular-nums">{{ counts.total }}</span>
                participant{{ counts.total === 1 ? '' : 's' }}<template v-if="slots !== undefined">, {{ slots ?? 'no limit on' }} slots</template>
            </template>
        </AppSeatStrip>
        <p v-if="counts.waitlisted || counts.cancelled" class="mt-1 text-xs text-csc-ink-subtle">
            <template v-if="counts.waitlisted">{{ counts.waitlisted }} waitlisted</template>
            <template v-if="counts.waitlisted && counts.cancelled">, </template>
            <template v-if="counts.cancelled">{{ counts.cancelled }} cancelled</template>
        </p>
    </div>
</template>
