<script setup>
import { computed, ref, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppRowActions from '@/Components/AppRowActions.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppSeatStrip from '@/Components/AppSeatStrip.vue';
import { dateParts, formatDateRange } from '@/dateRange';
import { useFilters, filteringClass } from '@/useFilters';

const props = defineProps({
    trainings: { type: Object, required: true },
    filters: { type: Object, required: true },
    tabs: { type: Array, required: true },
    // The whole catalogue, not the filtered page — see the controller.
    summary: { type: Object, required: true },
    /** `manage` is the pen: create and edit. Reading a roster needs neither. */
    can: { type: Object, default: () => ({}) },
    /** The office every head on this page belongs to, or null for the region. */
    scopedTo: { type: String, default: null },
});

const search = ref(props.filters.search ?? '');
const status = ref(props.filters.status ?? '');

// `tabs` counts every status across the whole catalogue — that is the point of
// the chips, so they are not reloaded with the narrowed rows.
const { filtering, apply } = useFilters({
    url: '/admin/trainings',
    only: ['trainings', 'filters'],
    query: () => ({
        search: search.value || undefined,
        status: status.value || undefined,
    }),
});

// The status chips act on the click; only the text box waits for a pause.
watch(search, () => apply());
watch(status, () => apply({ immediate: true }));

/*
 * What can be done with one run, listed once for both layouts. The roster is
 * the destination for anyone; the pen is `can.manage`.
 */
const actionsFor = (training) => [
    { label: 'Roster', icon: 'users', href: training.roster_url },
    ...(props.can.manage ? [{ label: 'Edit', icon: 'pencil', href: training.edit_url }] : []),
];

/*
 * A run in session says so instead of "Published": that is true of every run
 * on the calendar, and the one happening today is the one being looked for.
 */
const badges = {
    draft: 'neutral',
    published: 'approved',
    closed: 'processing',
    completed: 'completed',
    cancelled: 'cancelled',
};

const badgeFor = (training) =>
    training.is_running
        ? { status: 'processing', label: 'In session' }
        : { status: badges[training.status], label: training.status_label };

/*
 * The page's runs under the month they start in. Upcoming runs arrive before
 * finished ones, so the current month can head two separate stretches.
 */
const months = computed(() => {
    const groups = [];

    for (const training of props.trainings.data) {
        const { day, month, year } = dateParts(training.starts_at);
        const label = `${month} ${year}`;

        if (groups.at(-1)?.label !== label) groups.push({ label, trainings: [] });
        groups.at(-1).trainings.push({ ...training, day, month });
    }

    return groups;
});

/*
 * Totals over the rows on screen, not the catalogue: the list is paginated, and
 * the heading beside them says so. "Seats taken" includes free registrations,
 * as it does on every strip above.
 */
const totals = computed(() => {
    const sum = (key) => props.trainings.data.reduce((acc, training) => acc + (training[key] ?? 0), 0);

    return [
        { label: 'Seats taken', value: sum('registered') + sum('free') },
        { label: 'Paid', value: sum('paid') },
        { label: 'Pending', value: sum('pending') },
        { label: 'Promissory', value: sum('promissory') },
        { label: 'Free', value: sum('free') },
        { label: 'Cancelled', value: sum('cancelled') },
    ];
});
</script>

<template>
    <Head title="Manage Trainings" />

    <AuthenticatedLayout title="Manage Trainings" current="admin-trainings">
        <div class="mx-auto max-w-7xl space-y-5">
            <div class="flex flex-col gap-3 lg:flex-row lg:items-center lg:justify-between">
                <input
                    v-model="search"
                    type="search"
                    placeholder="Search by title…"
                    aria-label="Search trainings"
                    class="w-full rounded-lg border border-csc-line bg-white px-4 py-2.5 text-sm text-csc-ink focus:border-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue lg:max-w-xs"
                />

                <div class="flex shrink-0 flex-wrap gap-2">
                    <!--
                        OTRS's FO Breakdown: participants per training, by field
                        office. Every staff role may open it; a Field Office
                        sees its own people only.
                    -->
                    <AppButton href="/admin/trainings/breakdown" variant="ghost" icon="building">
                        Field Office Breakdown
                    </AppButton>
                    <AppButton v-if="can.manage" href="/admin/trainings/create" icon="plus">New Training</AppButton>
                </div>
            </div>

            <!--
                Same notice the roster carries, for the same reason: every head
                counted below is one of this office's, and a scoped figure that
                does not say so is indistinguishable from a wrong one. The runs
                themselves are the whole region's — a training with none of this
                office's people still belongs on the list, at zero.
            -->
            <AppAlert v-if="scopedTo" tone="info">
                Participant counts are for <strong>{{ scopedTo }}</strong> only. Every training in the region is
                listed.
            </AppAlert>

            <!--
                When, not what — the chips below already carry one count per
                status, so a tile for "Published" would be the same number
                twice. These answer the question the chips cannot: a run's
                status says it is published, not whether it is happening this
                morning.

                Runs, never people. The catalogue is regional while participant
                counts are scoped to a field office, so a row mixing the two
                would need a "your office only" caveat on half of it — which is
                exactly the confusion the notice above exists to prevent.
            -->
            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <AppStatTile
                    label="Running Now"
                    :value="summary.running"
                    icon="clock"
                    :tone="summary.running > 0 ? 'warning' : 'brand'"
                    :caption="summary.running > 0 ? 'Attendance is being taken' : 'Nothing in session'"
                />
                <AppStatTile
                    label="Starts This Week"
                    :value="summary.this_week"
                    icon="calendar"
                    caption="Next seven days"
                />
                <AppStatTile label="Upcoming" :value="summary.upcoming" icon="arrow-forward" />
                <AppStatTile
                    label="Ended"
                    :value="summary.ended"
                    icon="check-circle"
                    caption="Rosters ready to close out"
                />
            </div>

            <!-- The "All" chip is one of the tabs the server sends, with the catalogue total on it. -->
            <AppFilterChips v-model="status" :options="tabs" aria-label="Filter trainings by status" />

            <!--
                 The results dim while a filtered visit is out. The controls above stay
                 live — narrowing further mid-request is the normal thing to do — but
                 these rows are already superseded, so they stop taking clicks until
                 they have been redrawn.
            -->
            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <AppCard v-if="!trainings.data.length" :padded="false">
                    <AppEmptyState
                        title="No trainings found"
                        :description="
                            can.manage
                                ? 'Create one, or clear the filters if you were searching.'
                                : 'Clear the filters if you were searching.'
                        "
                        icon="calendar"
                    >
                        <template v-if="can.manage" #action>
                            <AppButton href="/admin/trainings/create" icon="plus">Create Training</AppButton>
                        </template>
                    </AppEmptyState>
                </AppCard>

                <template v-else>
                    <!--
                        One list at every width: the row stacks on a phone
                        rather than being drawn a second time as a card.
                    -->
                    <section v-for="group in months" :key="group.trainings[0].id" :aria-label="group.label">
                        <h2 class="mb-2 text-sm font-semibold text-csc-ink-muted">{{ group.label }}</h2>
                        <ul class="divide-y divide-csc-line overflow-hidden rounded-xl border border-csc-line bg-white shadow-sm">
                            <li
                                v-for="training in group.trainings"
                                :key="training.id"
                                class="grid gap-4 p-4 transition-colors duration-150 hover:bg-csc-blue-tint/40 sm:px-5 sm:grid-cols-[minmax(0,1fr)_auto] xl:grid-cols-[minmax(0,1.2fr)_minmax(0,1fr)_auto] xl:items-center xl:gap-6"
                            >
                                <div class="flex min-w-0 gap-4">
                                    <AppDateTile :day="training.day" :month="training.month" />
                                    <div class="min-w-0">
                                        <div class="flex flex-wrap items-center gap-x-2.5 gap-y-1.5">
                                            <h3 class="leading-snug font-semibold">
                                                <Link
                                                    :href="training.roster_url"
                                                    class="text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                >
                                                    {{ training.title }}
                                                </Link>
                                            </h3>
                                            <AppBadge v-bind="badgeFor(training)" />
                                            <AppBadge v-if="training.is_supervisory" status="supervisory" />
                                            <AppBadge v-if="training.invite_only" label="Invite only" />
                                        </div>
                                        <p class="mt-1 text-xs text-csc-ink-muted">
                                            {{ formatDateRange(training.starts_at, training.ends_at) }}
                                        </p>
                                        <p class="mt-0.5 flex items-start gap-1 text-xs text-csc-ink-subtle">
                                            <AppIcon name="map-pin" size="sm" class="shrink-0" />
                                            {{ training.venue }}
                                        </p>
                                    </div>
                                </div>

                                <div class="sm:max-xl:order-last sm:max-xl:col-span-2">
                                    <AppSeatStrip
                                        :paid="training.paid"
                                        :free="training.free"
                                        :promissory="training.promissory"
                                        :pending="training.pending"
                                        :capacity="training.capacity"
                                    />
                                    <p v-if="training.cancelled" class="mt-1 text-xs text-csc-ink-subtle">
                                        {{ training.cancelled }} cancelled
                                    </p>
                                </div>

                                <AppRowActions :actions="actionsFor(training)" layout="card" />
                            </li>
                        </ul>
                    </section>

                    <section
                        aria-label="Totals for the trainings on this page"
                        class="rounded-xl border border-csc-line bg-csc-blue-tint/60 p-4 sm:px-5"
                    >
                        <h2 class="text-sm font-semibold text-csc-blue">Totals for this page</h2>
                        <dl class="mt-2 grid grid-cols-2 gap-x-6 gap-y-2 text-sm sm:grid-cols-3 xl:grid-cols-6">
                            <div v-for="total in totals" :key="total.label">
                                <dt class="text-xs text-csc-ink-muted">{{ total.label }}</dt>
                                <dd class="font-semibold text-csc-ink tabular-nums">{{ total.value }}</dd>
                            </div>
                        </dl>
                    </section>

                    <AppPagination :pagination="trainings" label="trainings" class="pt-2" />
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
