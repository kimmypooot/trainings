<script setup>
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppIcon from '@/Components/AppIcon.vue';
import { weekBars } from '@/calendarLanes';
import { formatDateRange } from '@/dateRange';
import { trainingStanding } from '@/statusTone';

const props = defineProps({
    month: { type: Object, required: true },
    weeks: { type: Array, required: true },
    trainings: { type: Array, required: true },
});

const weekdays = ['Sun', 'Mon', 'Tue', 'Wed', 'Thu', 'Fri', 'Sat'];

/*
 * A bar says one of three things, because that is what decides whether it is
 * worth opening: you are on it, you could be, or you cannot be right now. The
 * list below spells out which reason, in the same colors.
 */
const kinds = {
    registered: { label: 'You are registered', icon: 'check', classes: 'border-csc-blue bg-csc-blue text-white hover:bg-csc-blue-deep' },
    open: { label: 'Open for registration', icon: null, classes: 'border-success/40 bg-success-soft text-success hover:border-success' },
    unavailable: { label: 'Not open for registration', icon: 'lock', classes: 'border-csc-line bg-csc-mist text-csc-ink-muted hover:border-csc-ink-subtle' },
};

const kindOf = (training) => {
    if (training.is_registered) return 'registered';

    return trainingStanding(training).status === 'verified' ? 'open' : 'unavailable';
};

const byId = computed(() => new Map(props.trainings.map((training) => [training.id, training])));

const calendar = computed(() =>
    props.weeks.map((days) => {
        const bars = weekBars(days).map((bar) => {
            const training = byId.value.get(bar.id);
            const kind = kinds[kindOf(training)];

            return {
                ...bar,
                kind,
                description: `${bar.title}, ${formatDateRange(training.starts_at, training.ends_at)}. ${kind.label}.`,
            };
        });

        return { days, bars, lanes: Math.max(0, ...bars.map((bar) => bar.lane + 1)) };
    })
);

const navButton =
    'grid size-10 place-items-center text-csc-blue transition-colors duration-150 hover:bg-csc-blue-tint focus-visible:outline-2 focus-visible:-outline-offset-2 focus-visible:outline-csc-blue';
</script>

<template>
    <Head :title="`Calendar — ${month.label}`" />

    <AuthenticatedLayout title="Learning &amp; Development Calendar" current="trainings-calendar">
        <div class="mx-auto max-w-7xl space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-3">
                <div class="flex flex-wrap items-center gap-3">
                    <h2 class="text-2xl font-bold text-csc-blue">{{ month.label }}</h2>
                    <div class="flex divide-x divide-csc-line overflow-hidden rounded-lg border border-csc-line bg-white">
                        <Link :href="`/trainings/calendar?month=${month.previous}`" preserve-scroll :class="navButton" aria-label="Previous month">
                            <AppIcon name="chevron-left" size="sm" />
                        </Link>
                        <Link :href="`/trainings/calendar?month=${month.next}`" preserve-scroll :class="navButton" aria-label="Next month">
                            <AppIcon name="chevron-right" size="sm" />
                        </Link>
                    </div>
                    <AppButton v-if="!month.is_current" href="/trainings/calendar" variant="ghost" size="sm">This month</AppButton>
                </div>

                <AppButton href="/trainings" variant="ghost" size="sm" icon="list">Browse as a list</AppButton>
            </div>

            <!--
                The month at a glance, from `md` where seven columns can hold a
                title. A run is one bar as wide as it is long. The list below
                carries every detail, and is all a phone gets.
            -->
            <section
                :aria-label="`Trainings running in ${month.label}, by week`"
                class="hidden overflow-hidden rounded-xl border border-csc-line bg-white shadow-sm md:block"
            >
                <div class="grid grid-cols-7 bg-csc-blue text-center text-xs font-semibold text-white" aria-hidden="true">
                    <span v-for="weekday in weekdays" :key="weekday" class="py-2.5">{{ weekday }}</span>
                </div>

                <div
                    v-for="week in calendar"
                    :key="week.days[0].date"
                    class="grid min-h-28 grid-cols-7 border-b border-csc-line last:border-b-0"
                    :style="{ gridTemplateRows: `auto repeat(${week.lanes}, auto) minmax(0.75rem, 1fr)` }"
                >
                    <div
                        v-for="(day, column) in week.days"
                        :key="day.date"
                        class="border-r border-csc-line p-1.5"
                        :class="[day.in_month ? '' : 'bg-csc-mist', column === 6 ? 'border-r-0' : '']"
                        :style="{ gridColumn: column + 1, gridRow: `1 / span ${week.lanes + 2}` }"
                    >
                        <time
                            :datetime="day.date"
                            :aria-current="day.is_today ? 'date' : undefined"
                            class="inline-grid h-7 min-w-7 place-items-center rounded-full px-1 text-xs font-semibold tabular-nums"
                            :class="day.is_today ? 'bg-csc-blue text-white' : day.in_month ? 'text-csc-ink' : 'text-csc-ink-subtle'"
                        >
                            {{ day.day }}
                        </time>
                    </div>

                    <!-- Keeps the bars clear of the day numbers, which sit in the cells behind them. -->
                    <span class="h-10" style="grid-column: 1; grid-row: 1" aria-hidden="true" />

                    <Link
                        v-for="bar in week.bars"
                        :key="bar.id"
                        :href="bar.url"
                        :title="bar.description"
                        :aria-label="bar.description"
                        class="relative mb-1 flex min-w-0 items-start gap-1 self-start border px-2 py-1 text-xs leading-snug font-semibold transition duration-150 focus-visible:outline-2 focus-visible:outline-offset-1 focus-visible:outline-csc-blue"
                        :class="[
                            bar.kind.classes,
                            bar.is_start ? 'ml-1 rounded-l-md' : 'border-l-0',
                            bar.is_end ? 'mr-1 rounded-r-md' : 'border-r-0',
                        ]"
                        :style="{ gridColumn: `${bar.column + 1} / span ${bar.span}`, gridRow: bar.lane + 2 }"
                    >
                        <AppIcon v-if="bar.kind.icon" :name="bar.kind.icon" size="sm" class="shrink-0" />
                        <span class="line-clamp-2 min-w-0 break-words">{{ bar.title }}</span>
                    </Link>
                </div>
            </section>

            <ul v-if="trainings.length" class="hidden flex-wrap gap-x-5 gap-y-2 text-xs text-csc-ink-muted md:flex" aria-label="What the colors mean">
                <li v-for="kind in kinds" :key="kind.label" class="inline-flex items-center gap-1.5">
                    <span class="grid h-5 w-7 place-items-center rounded border" :class="kind.classes" aria-hidden="true">
                        <AppIcon v-if="kind.icon" :name="kind.icon" size="sm" />
                    </span>
                    {{ kind.label }}
                </li>
            </ul>

            <section aria-labelledby="month-list">
                <h2 id="month-list" class="mb-2 text-sm font-semibold text-csc-ink-muted">
                    <template v-if="trainings.length">
                        {{ trainings.length }} training{{ trainings.length === 1 ? '' : 's' }} in {{ month.label }}
                    </template>
                    <template v-else>{{ month.label }}</template>
                </h2>

                <ul
                    v-if="trainings.length"
                    class="divide-y divide-csc-line overflow-hidden rounded-xl border border-csc-line bg-white shadow-sm"
                >
                    <li
                        v-for="training in trainings"
                        :key="training.id"
                        class="relative flex gap-4 p-4 transition-colors duration-150 hover:bg-csc-blue-tint/40 sm:px-5"
                    >
                        <AppDateTile :day="training.day" :month="training.month" />
                        <div class="flex min-w-0 flex-1 flex-col gap-2 lg:flex-row lg:items-center lg:justify-between lg:gap-6">
                            <div class="min-w-0">
                                <h3 class="leading-snug font-semibold">
                                    <!-- The whole row opens the training. -->
                                    <Link
                                        :href="training.url"
                                        class="text-csc-blue after:absolute after:inset-0 hover:underline focus-visible:outline-none focus-visible:after:outline-2 focus-visible:after:-outline-offset-2 focus-visible:after:outline-csc-blue"
                                    >
                                        {{ training.title }}
                                    </Link>
                                </h3>
                                <p class="mt-1 text-xs text-csc-ink-muted">
                                    {{ formatDateRange(training.starts_at, training.ends_at) }}, {{ training.mode_label }}
                                </p>
                                <p v-if="training.venue" class="mt-0.5 flex items-start gap-1 text-xs text-csc-ink-subtle">
                                    <AppIcon name="map-pin" size="sm" class="shrink-0" />
                                    {{ training.venue }}
                                </p>
                            </div>
                            <div class="flex shrink-0 flex-wrap items-center gap-x-3 gap-y-1">
                                <span
                                    v-if="kindOf(training) === 'open' && training.slots_remaining !== null"
                                    class="text-xs text-csc-ink-muted"
                                >
                                    {{ training.slots_remaining }} slot{{ training.slots_remaining === 1 ? '' : 's' }} left
                                </span>
                                <AppBadge v-bind="trainingStanding(training)" />
                            </div>
                        </div>
                    </li>
                </ul>

                <div v-else class="rounded-xl border border-csc-line bg-white shadow-sm">
                    <AppEmptyState
                        title="Nothing scheduled this month"
                        description="Use the arrows above to look at another month, or browse every training on offer."
                        icon="calendar"
                    >
                        <template #action>
                            <AppButton href="/trainings" size="sm" icon="list">Browse trainings</AppButton>
                        </template>
                    </AppEmptyState>
                </div>
            </section>
        </div>
    </AuthenticatedLayout>
</template>
