<script setup>
import { computed } from 'vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppIcon from '@/Components/AppIcon.vue';
import ProgramStatusPill from '@/Components/ProgramStatusPill.vue';
import { spansMultipleDays } from '@/dateRange';

/**
 * One program in the public catalogue.
 *
 * Shared by the landing page and /programs so a visitor who follows "View all
 * programs" does not meet the same run described two different ways. The shape
 * is PublicCatalogService::card().
 *
 * The whole card is the button — clicking anywhere opens the detail modal the
 * parent owns.
 */
const props = defineProps({
    program: { type: Object, required: true },
    /** The soonest run that can still be joined: twice the width, with its description. */
    lead: { type: Boolean, default: false },
});

defineEmits(['open']);

// null capacity means the run has no cap, so there is nothing to count down.
const slotsLabel = (remaining) =>
    remaining === null ? 'Open enrolment' : `${remaining} ${remaining === 1 ? 'slot' : 'slots'} left`;

// The server sends "Jan 14, 2027"; the tile wants its first two words.
const startsOn = computed(() => {
    const [month, day] = props.program.starts_at.replace(',', '').split(' ');

    return { month, day };
});

// Seats are only worth drawing while one can still be taken.
const filled = computed(() => {
    const { capacity, slots_remaining: left, status } = props.program;

    return capacity && !['full', 'ongoing', 'closed'].includes(status)
        ? Math.round(((capacity - left) / capacity) * 100)
        : null;
});

const money = (value) =>
    Number(value).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });
</script>

<template>
    <button
        type="button"
        class="group flex cursor-pointer flex-col overflow-hidden rounded-2xl border border-csc-line bg-white text-left shadow-sm transition duration-200 hover:-translate-y-1 hover:border-csc-blue/30 hover:shadow-lg focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
        :class="lead ? 'sm:col-span-2' : ''"
        @click="$emit('open', program)"
    >
        <span class="flex flex-1 flex-col p-6">
            <!-- Status first: it decides whether the rest of the card is actionable. -->
            <span class="flex flex-wrap items-center gap-2">
                <span v-if="lead" class="text-sm font-semibold text-csc-blue">Next you can join</span>
                <ProgramStatusPill :status="program.status" :label="program.status_label" />
                <AppBadge v-if="program.is_supervisory" status="supervisory" />
            </span>

            <span class="mt-4 flex gap-4">
                <AppDateTile :day="startsOn.day" :month="startsOn.month" />
                <span class="min-w-0">
                    <h3 class="leading-snug font-semibold text-balance text-csc-blue" :class="lead ? 'text-xl sm:text-2xl' : 'text-lg'">{{ program.title }}</h3>
                    <span class="mt-1 block text-sm text-csc-ink-muted">
                        {{ program.starts_at }}
                        <!-- A single-day run stores the same date twice; "Oct 4 – Oct 4" is noise. -->
                        <template v-if="spansMultipleDays(program.starts_at, program.ends_at)">
                            – {{ program.ends_at }}
                        </template>
                    </span>
                </span>
            </span>

            <span
                v-if="lead && program.description"
                class="mt-5 line-clamp-3 max-w-prose text-sm leading-relaxed text-csc-ink-muted"
            >
                {{ program.description }}
            </span>

            <span class="mt-5 block space-y-2.5 text-sm text-csc-ink-muted">
                <span class="flex items-start gap-2">
                    <AppIcon name="map-pin" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                    <span>{{ program.venue }}</span>
                </span>
                <span class="flex items-start gap-2">
                    <AppIcon name="link" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                    <span>{{ program.mode }}</span>
                </span>
                <!--
                    A seat count only means something while seats can still be
                    taken; on a full or already-running program it contradicts
                    the status pill.
                -->
                <span class="flex items-start gap-2">
                    <AppIcon name="users" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                    <span v-if="program.status === 'full'">No slots remaining</span>
                    <span v-else-if="program.status === 'ongoing'">Currently in session</span>
                    <span v-else class="flex-1">
                        {{ slotsLabel(program.slots_remaining) }}
                        <!-- Decorative: the figure beside it is the accessible reading. -->
                        <span
                            v-if="filled !== null"
                            class="mt-2 block h-1.5 overflow-hidden rounded-full bg-csc-blue-tint"
                            aria-hidden="true"
                        >
                            <span
                                class="wipe-in block h-full rounded-full"
                                :class="filled >= 80 ? 'bg-warning' : 'bg-csc-blue'"
                                :style="{ width: `${filled}%` }"
                            />
                        </span>
                    </span>
                </span>
            </span>
        </span>

        <!-- The fee is the other thing a visitor decides on, so it holds the
             foot of the card beside the way in. -->
        <span class="flex items-center justify-between gap-3 border-t border-csc-line px-6 py-4 text-sm">
            <span v-if="program.payment_required" class="text-base font-semibold text-csc-ink">
                ₱{{ money(program.payment_amount) }}
            </span>
            <span v-else class="text-base font-semibold text-success">Free of charge</span>

            <span class="inline-flex items-center gap-1.5 font-semibold text-csc-blue">
                View details
                <AppIcon
                    name="arrow-forward"
                    size="sm"
                    class="transition-transform duration-200 group-hover:translate-x-1"
                />
            </span>
        </span>
    </button>
</template>
