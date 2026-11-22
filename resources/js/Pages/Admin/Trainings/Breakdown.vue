<script setup>
/**
 * Field Office Breakdown — OTRS's `fo-breakdown.php`, reached from the button
 * on Manage Trainings.
 *
 * One table, two directions:
 *  - no training picked: one row per training, counting one office's people
 *    (or everyone's), with mode tabs, a search and an office picker;
 *  - a training picked: that training, one row per CSC field office, every
 *    active office listed with its statistics, zeros included.
 *
 * Neither table scrolls sideways. The training list only appears from `xl`,
 * where all its columns fit; narrower screens get cards. The per-office table
 * has fewer columns and fits from `lg`. Row actions are icons whose label
 * appears as a tooltip to their left on hover or keyboard focus.
 *
 * A Field Office sees only its own people and gets no office picker — the
 * server forces the office (TrainingBreakdown::filtersFrom).
 */
import { computed, ref, watch } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppCombobox from '@/Components/AppCombobox.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppSelect from '@/Components/AppSelect.vue';
import { spansMultipleDays } from '@/dateRange';
import { useDownload } from '@/useDownload';
import { useFilters, filteringClass } from '@/useFilters';

const props = defineProps({
    rows: { type: Object, default: null },
    training: { type: Object, default: null },
    officeRows: { type: Array, default: () => [] },
    totals: { type: Object, required: true },
    modeCounts: { type: Object, default: () => ({}) },
    columns: { type: Array, required: true },
    modes: { type: Array, required: true },
    offices: { type: Array, default: () => [] },
    trainingOptions: { type: Array, default: () => [] },
    scopeLabel: { type: String, required: true },
    scoped: { type: Boolean, default: false },
    filters: { type: Object, default: () => ({}) },
});

const search = ref(props.filters.search ?? '');
const mode = ref(props.filters.mode || null);
const office = ref(props.filters.office ?? '');
const pickedTraining = ref(props.filters.training ?? '');

const { filtering, apply } = useFilters({
    url: '/admin/trainings/breakdown',
    only: ['rows', 'training', 'officeRows', 'totals', 'modeCounts', 'scopeLabel', 'filters'],
    watch: [search],
    query: () => ({
        search: search.value || undefined,
        mode: mode.value || undefined,
        office: office.value || undefined,
        training: pickedTraining.value || undefined,
    }),
    preserveScroll: true,
});

// The search box debounces; a tab, an office or a training is a click and goes at once.
watch([mode, office, pickedTraining], () => apply({ immediate: true }));

const showByOffice = (id) => {
    pickedTraining.value = id;
};

const modeChips = computed(() =>
    props.modes.map((entry) => ({ ...entry, count: props.modeCounts[entry.value] ?? 0 }))
);

const officeOptions = computed(() => [{ value: '', label: 'All field offices' }, ...props.offices]);
const trainingPicker = computed(() => [{ value: '', label: 'All trainings — one row per training' }, ...props.trainingOptions]);

/*
 * Colour says something only where the number does: paid is good news,
 * unpaid and waiting want attention, cancelled is a loss. A zero is plain
 * and quiet so a column of them reads as empty at a glance.
 */
const tone = (key, value) => {
    if (!value) return 'text-csc-ink-subtle';
    if (key === 'total') return 'font-semibold text-csc-ink';
    if (key === 'paid') return 'font-semibold text-success';
    if (key === 'unpaid' || key === 'for_verification') return 'font-semibold text-warning';
    if (key === 'cancelled') return 'text-danger';
    return 'text-csc-ink';
};

const { downloading, start } = useDownload();

const exportUrl = (format) => {
    const params = new URLSearchParams({ format });

    if (pickedTraining.value) {
        params.set('training', pickedTraining.value);
    } else {
        if (search.value) params.set('search', search.value);
        if (mode.value) params.set('mode', mode.value);
        if (office.value) params.set('office', office.value);
    }

    return `/admin/exports/trainings-breakdown?${params}`;
};

/* The icon actions' tooltip — to the left of the button, on hover and on focus. */
const tip =
    'pointer-events-none absolute top-1/2 right-full z-(--z-popover) mr-2 -translate-y-1/2 translate-x-1 rounded-md bg-csc-ink px-2 py-1 text-xs font-semibold whitespace-nowrap text-white opacity-0 shadow-md transition duration-150 group-hover/act:translate-x-0 group-hover/act:opacity-100 group-focus-visible/act:translate-x-0 group-focus-visible/act:opacity-100';
const iconButton =
    'group/act relative inline-flex size-8 items-center justify-center rounded-md focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue';
</script>

<template>
    <Head title="Field Office Breakdown" />

    <AuthenticatedLayout title="Field Office Breakdown" current="admin-trainings">
        <div class="mx-auto max-w-7xl space-y-5">
            <Link
                href="/admin/trainings"
                class="inline-flex items-center gap-1.5 rounded text-sm font-medium text-csc-ink-muted hover:text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            >
                <AppIcon name="chevron-left" size="sm" />
                Manage Trainings
            </Link>

            <AppCard allow-overflow>
                <div class="flex flex-col gap-1">
                    <h2 class="text-lg font-semibold text-csc-ink">Participants per training, by field office</h2>
                    <p class="text-sm text-csc-ink-muted">
                        <template v-if="training">
                            Every field office's participants on one training.
                        </template>
                        <template v-else>
                            Showing <span class="font-semibold text-csc-ink">{{ scopeLabel }}</span>.
                        </template>
                        <template v-if="scoped"> Only your office's participants are counted.</template>
                        <template v-else-if="!training"> Pick a training to see every field office on it.</template>
                    </p>
                </div>

                <!--
                    The picker and the downloads share one baseline: no hint
                    line under the field (it would push the buttons down to its
                    bottom), and buttons at the field's own height.
                -->
                <div class="mt-4 grid gap-3 lg:grid-cols-[minmax(0,1fr)_auto] lg:items-end">
                    <AppCombobox
                        v-model="pickedTraining"
                        label="Training"
                        :options="trainingPicker"
                        placeholder="Type a training title to break it down by field office…"
                        empty-text="No training matches that title."
                    />
                    <div class="flex flex-wrap gap-2">
                        <AppButton
                            v-for="format in ['csv', 'xlsx']"
                            :key="format"
                            :href="exportUrl(format)"
                            variant="ghost"
                            size="md"
                            icon="download"
                            external
                            :loading="downloading === exportUrl(format)"
                            @click.prevent="start(exportUrl(format))"
                        >
                            {{ format === 'csv' ? 'CSV' : 'Excel' }}
                        </AppButton>
                    </div>
                </div>

                <!-- The list's own filters; they mean nothing once a training is picked. -->
                <template v-if="!training">
                    <div class="mt-3 grid gap-3 sm:grid-cols-2">
                        <div>
                            <label for="breakdown-search" class="mb-1.5 block text-sm font-medium text-csc-ink">Search</label>
                            <input
                                id="breakdown-search"
                                v-model="search"
                                type="search"
                                placeholder="Training title…"
                                class="w-full rounded-lg border border-csc-line bg-white px-4 py-2.5 text-sm text-csc-ink focus:border-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                            />
                        </div>
                        <AppSelect v-if="!scoped" v-model="office" label="Field office" :options="officeOptions" />
                    </div>

                    <AppFilterChips
                        v-model="mode"
                        :options="modeChips"
                        aria-label="Filter by mode"
                        allow-all
                        all-label="All modes"
                        :all-count="modeCounts.all ?? 0"
                        class="mt-4"
                    />
                </template>
            </AppCard>

            <!-- ============ One training, every field office ============ -->
            <AppCard v-if="training" :padded="false">
                <div class="flex flex-col gap-3 border-b border-csc-line px-5 py-4 sm:flex-row sm:items-start sm:justify-between">
                    <div class="min-w-0">
                        <p class="text-base font-semibold text-csc-ink">{{ training.title }}</p>
                        <p class="mt-0.5 text-sm text-csc-ink-muted">
                            {{ training.starts_at }}<template v-if="spansMultipleDays(training.starts_at, training.ends_at)"> – {{ training.ends_at }}</template>
                            · {{ training.mode }}<template v-if="training.venue"> · {{ training.venue }}</template>
                            · {{ training.capacity ?? '—' }} slots<template v-if="!training.payment_required"> · Free</template>
                        </p>
                    </div>
                    <div class="flex shrink-0 gap-2">
                        <AppButton size="sm" variant="ghost" icon="chevron-left" @click="showByOffice('')">All trainings</AppButton>
                        <AppButton :href="`${training.roster_url}#participants`" size="sm" icon="eye">Roster</AppButton>
                    </div>
                </div>

                <div class="hidden lg:block" :class="filteringClass(filtering)" :aria-busy="filtering">
                    <table class="data-table w-full text-left text-sm">
                        <thead class="text-xs uppercase">
                            <tr>
                                <th scope="col" class="px-4 py-3 font-semibold text-csc-ink-muted">Field office</th>
                                <th
                                    v-for="column in columns"
                                    :key="column.key"
                                    scope="col"
                                    class="w-[9%] px-2 py-3 text-center text-2xs leading-tight font-semibold text-csc-ink-muted"
                                >
                                    {{ column.label }}
                                </th>
                            </tr>
                        </thead>
                        <tbody>
                            <tr v-for="row in officeRows" :key="row.id ?? 'none'">
                                <td class="px-4 py-3 font-medium text-csc-ink">{{ row.name }}</td>
                                <td
                                    v-for="column in columns"
                                    :key="column.key"
                                    class="px-2 py-3 text-center tabular-nums"
                                    :class="tone(column.key, row.counts[column.key])"
                                >
                                    {{ row.counts[column.key] }}
                                </td>
                            </tr>
                        </tbody>
                        <tfoot>
                            <tr class="border-t-2 border-csc-blue/25 bg-csc-blue-tint">
                                <th scope="row" class="px-4 py-3 text-xs font-semibold tracking-wide text-csc-blue-deep uppercase">
                                    Total, {{ officeRows.length }} office(s)
                                </th>
                                <td
                                    v-for="column in columns"
                                    :key="column.key"
                                    class="border-r border-csc-line px-2 py-3 text-center font-bold text-csc-blue-deep tabular-nums last:border-r-0"
                                >
                                    {{ totals[column.key] ?? 0 }}
                                </td>
                            </tr>
                        </tfoot>
                    </table>
                </div>

                <ul class="divide-y divide-csc-line lg:hidden" :class="filteringClass(filtering)">
                    <li v-for="row in officeRows" :key="row.id ?? 'none'" class="p-4">
                        <p class="font-semibold text-csc-ink">{{ row.name }}</p>
                        <dl class="mt-3 grid grid-cols-4 gap-px overflow-hidden rounded-lg border border-csc-line bg-csc-line text-center">
                            <div v-for="column in columns" :key="column.key" class="bg-white px-1 py-2">
                                <dt class="text-2xs leading-tight text-csc-ink-subtle">{{ column.label }}</dt>
                                <dd class="mt-0.5 text-sm tabular-nums" :class="tone(column.key, row.counts[column.key])">
                                    {{ row.counts[column.key] }}
                                </dd>
                            </div>
                        </dl>
                    </li>
                    <li class="bg-csc-blue-tint p-4">
                        <p class="text-xs font-semibold tracking-wide text-csc-blue-deep uppercase">Total</p>
                        <dl class="mt-2 grid grid-cols-4 gap-2 text-center">
                            <div v-for="column in columns" :key="column.key">
                                <dt class="text-2xs text-csc-ink-subtle">{{ column.label }}</dt>
                                <dd class="text-sm font-bold text-csc-blue-deep tabular-nums">{{ totals[column.key] ?? 0 }}</dd>
                            </div>
                        </dl>
                    </li>
                </ul>
            </AppCard>

            <!-- ============ Every training, one office (or all) ============ -->
            <AppCard v-else :padded="false">
                <AppEmptyState
                    v-if="!rows || rows.data.length === 0"
                    icon="building"
                    title="No trainings to show"
                    :description="
                        filters.office || filters.search || filters.mode
                            ? 'Nobody from this office is on a training that matches. Try another office, mode or search.'
                            : 'There are no published trainings yet.'
                    "
                    class="py-10"
                />

                <template v-else>
                    <div class="hidden xl:block" :class="filteringClass(filtering)" :aria-busy="filtering">
                        <table class="data-table w-full text-left text-sm">
                            <thead class="text-xs uppercase">
                                <tr>
                                    <th rowspan="2" scope="col" class="px-4 py-3 align-bottom font-semibold text-csc-ink-muted">Training</th>
                                    <th rowspan="2" scope="col" class="px-3 py-3 align-bottom font-semibold text-csc-ink-muted">Date</th>
                                    <th rowspan="2" scope="col" class="px-2 py-3 text-center align-bottom font-semibold text-csc-ink-muted">Slots</th>
                                    <th
                                        :colspan="columns.length"
                                        scope="colgroup"
                                        class="px-2 py-2 text-center font-semibold tracking-wide text-csc-blue-deep normal-case"
                                    >
                                        {{ scopeLabel }}
                                    </th>
                                    <th rowspan="2" scope="col" class="w-24 px-2 py-3 align-bottom">
                                        <span class="sr-only">Actions</span>
                                    </th>
                                </tr>
                                <tr>
                                    <th
                                        v-for="column in columns"
                                        :key="column.key"
                                        scope="col"
                                        class="w-[6.5%] px-1.5 py-2 text-center text-2xs leading-tight font-semibold text-csc-ink-muted"
                                    >
                                        {{ column.label }}
                                    </th>
                                </tr>
                            </thead>
                            <tbody>
                                <tr v-for="row in rows.data" :key="row.id">
                                    <td class="px-4 py-3 align-top">
                                        <p class="font-medium text-csc-ink">{{ row.title }}</p>
                                        <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                            {{ row.mode }}<template v-if="!row.payment_required"> · Free</template>
                                            <template v-if="row.venue"> · {{ row.venue }}</template>
                                        </p>
                                    </td>
                                    <td class="px-3 py-3 align-top text-xs whitespace-nowrap text-csc-ink-muted">
                                        {{ row.starts_at }}
                                        <template v-if="spansMultipleDays(row.starts_at, row.ends_at)">
                                            <br />– {{ row.ends_at }}
                                        </template>
                                    </td>
                                    <td class="px-2 py-3 text-center align-top text-csc-ink-muted tabular-nums">{{ row.capacity ?? '—' }}</td>
                                    <td
                                        v-for="column in columns"
                                        :key="column.key"
                                        class="px-1.5 py-3 text-center align-top tabular-nums"
                                        :class="tone(column.key, row.counts[column.key])"
                                    >
                                        {{ row.counts[column.key] }}
                                    </td>
                                    <td class="px-2 py-3 align-top">
                                        <div class="flex items-center justify-center gap-1.5">
                                            <button
                                                type="button"
                                                :class="[iconButton, 'border border-csc-line bg-white text-csc-blue hover:border-csc-blue']"
                                                :aria-label="`Break ${row.title} down by field office`"
                                                @click="showByOffice(row.id)"
                                            >
                                                <AppIcon name="building" size="sm" />
                                                <span aria-hidden="true" :class="tip">
                                                    By field office
                                                    <span class="absolute top-1/2 -right-1 size-2 -translate-y-1/2 rotate-45 bg-csc-ink" />
                                                </span>
                                            </button>
                                            <Link
                                                :href="`${row.roster_url}#participants`"
                                                :aria-label="`View participants of ${row.title}`"
                                                :class="[iconButton, 'bg-csc-blue text-white hover:bg-csc-blue-deep']"
                                            >
                                                <AppIcon name="eye" size="sm" />
                                                <span aria-hidden="true" :class="tip">
                                                    View
                                                    <span class="absolute top-1/2 -right-1 size-2 -translate-y-1/2 rotate-45 bg-csc-ink" />
                                                </span>
                                            </Link>
                                        </div>
                                    </td>
                                </tr>
                            </tbody>
                            <!-- Across every page the filters match, not only this one. -->
                            <tfoot>
                                <tr class="border-t-2 border-csc-blue/25 bg-csc-blue-tint">
                                    <th scope="row" colspan="3" class="px-4 py-3 text-right text-xs font-semibold tracking-wide text-csc-blue-deep uppercase">
                                        Total, all {{ rows.total }} training(s)
                                    </th>
                                    <td
                                        v-for="column in columns"
                                        :key="column.key"
                                        class="border-r border-csc-line px-1.5 py-3 text-center font-bold text-csc-blue-deep tabular-nums"
                                    >
                                        {{ totals[column.key] ?? 0 }}
                                    </td>
                                    <td class="px-2 py-3" />
                                </tr>
                            </tfoot>
                        </table>
                    </div>

                    <!-- Narrower screens: the same figures, one card per training. -->
                    <ul class="divide-y divide-csc-line xl:hidden" :class="filteringClass(filtering)" :aria-busy="filtering">
                        <li v-for="row in rows.data" :key="row.id" class="p-4">
                            <p class="font-semibold text-csc-ink">{{ row.title }}</p>
                            <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                {{ row.starts_at }}<template v-if="spansMultipleDays(row.starts_at, row.ends_at)"> – {{ row.ends_at }}</template>
                                · {{ row.mode }} · {{ row.capacity ?? '—' }} slots
                            </p>
                            <dl class="mt-3 grid grid-cols-4 gap-px overflow-hidden rounded-lg border border-csc-line bg-csc-line text-center">
                                <div v-for="column in columns" :key="column.key" class="bg-white px-1 py-2">
                                    <dt class="text-2xs leading-tight text-csc-ink-subtle">{{ column.label }}</dt>
                                    <dd class="mt-0.5 text-sm tabular-nums" :class="tone(column.key, row.counts[column.key])">
                                        {{ row.counts[column.key] }}
                                    </dd>
                                </div>
                            </dl>
                            <div class="mt-3 flex flex-wrap gap-2">
                                <AppButton size="sm" variant="ghost" icon="building" @click="showByOffice(row.id)">By field office</AppButton>
                                <AppButton
                                    :href="`${row.roster_url}#participants`"
                                    :aria-label="`View participants of ${row.title}`"
                                    size="sm"
                                    icon="eye"
                                >
                                    View
                                </AppButton>
                            </div>
                        </li>
                        <li class="bg-csc-blue-tint p-4">
                            <p class="text-xs font-semibold tracking-wide text-csc-blue-deep uppercase">
                                Total, all {{ rows.total }} training(s)
                            </p>
                            <dl class="mt-2 grid grid-cols-4 gap-2 text-center">
                                <div v-for="column in columns" :key="column.key">
                                    <dt class="text-2xs text-csc-ink-subtle">{{ column.label }}</dt>
                                    <dd class="text-sm font-bold text-csc-blue-deep tabular-nums">{{ totals[column.key] ?? 0 }}</dd>
                                </div>
                            </dl>
                        </li>
                    </ul>

                    <AppPagination :pagination="rows" label="trainings" preserve-scroll class="px-4 py-3" />
                </template>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
