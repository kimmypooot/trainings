<script setup>
import { computed, onMounted, ref, watch } from 'vue';
import { Head, router } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppCard from '@/Components/AppCard.vue';
import AppInput from '@/Components/AppInput.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import AppTabs from '@/Components/AppTabs.vue';
import AppTrendChart from '@/Components/AppTrendChart.vue';
import { formatCount } from '@/charts';

const props = defineProps({
    summary: { type: Object, required: true },
    daily: { type: Array, required: true },
    monthly: { type: Array, required: true },
    quarterly: { type: Array, required: true },
    yearly: { type: Array, required: true },
    filters: { type: Object, required: true },
    years: { type: Array, required: true },
    limits: { type: Object, required: true },
});

const tabs = [
    { key: 'day', label: 'Day' },
    { key: 'month', label: 'Month' },
    { key: 'quarter', label: 'Quarter' },
    { key: 'year', label: 'Year' },
];

// The open tab lives in the fragment, like the roster's, so a reload or a
// shared link lands on the breakdown that was being read.
const view = ref('day');

onMounted(() => {
    const hash = window.location.hash.replace('#', '');

    if (tabs.some((tab) => tab.key === hash)) {
        view.value = hash;
    }
});

watch(view, (value) => {
    window.history.replaceState(window.history.state, '', `${window.location.pathname}${window.location.search}#${value}`);
});

const month = ref(props.filters.month);
const year = ref(String(props.filters.year));

watch(() => props.filters, (filters) => {
    month.value = filters.month;
    year.value = String(filters.year);
});

/*
 * Only the breakdowns a picker changes are reloaded. The summary tiles and
 * the yearly rows do not depend on either picker, so asking for them again
 * would only cost the queries.
 */
function reload(params) {
    router.get(
        `/admin/visitors#${view.value}`,
        { month: month.value, year: year.value, ...params },
        { preserveState: true, preserveScroll: true, replace: true, only: ['daily', 'monthly', 'quarterly', 'filters'] },
    );
}

watch(month, (value) => {
    if (value && value !== props.filters.month) reload({ month: value });
});

watch(year, (value) => {
    if (value && value !== String(props.filters.year)) reload({ year: value });
});

const yearOptions = computed(() => props.years.map((value) => ({ value: String(value), label: String(value) })));

const monthLabel = computed(() => {
    const [y, m] = props.filters.month.split('-').map(Number);

    return new Date(y, m - 1, 1).toLocaleDateString('en-PH', { month: 'long', year: 'numeric' });
});

const current = computed(() => {
    switch (view.value) {
        case 'month':
            return { rows: props.monthly, title: `Visitors per month, ${props.filters.year}`, period: 'Month' };
        case 'quarter':
            return { rows: props.quarterly, title: `Visitors per quarter, ${props.filters.year}`, period: 'Quarter' };
        case 'year':
            return { rows: props.yearly, title: 'Visitors per year', period: 'Year' };
        default:
            return { rows: props.daily, title: `Visitors per day, ${monthLabel.value}`, period: 'Day' };
    }
});

const total = computed(() => current.value.rows.reduce((sum, row) => sum + Number(row.value), 0));
const peak = computed(() => Math.max(0, ...current.value.rows.map((row) => Number(row.value))));
const average = computed(() => (current.value.rows.length ? total.value / current.value.rows.length : 0));

const busiest = computed(() =>
    peak.value > 0 ? current.value.rows.find((row) => Number(row.value) === peak.value) : null,
);

function share(value) {
    return total.value > 0 ? (Number(value) / total.value) * 100 : 0;
}

const averageLabel = computed(() => ({ day: 'Daily average', month: 'Monthly average', quarter: 'Quarterly average', year: 'Yearly average' })[view.value]);
</script>

<template>
    <Head title="Site Visitors" />

    <AuthenticatedLayout title="Site Visitors" current="admin-visitors">
        <div class="mx-auto max-w-7xl space-y-5">
            <div class="grid grid-cols-2 gap-3 md:grid-cols-3 xl:grid-cols-5 max-md:[&>:last-child]:col-span-2">
                <AppStatTile
                    label="Today"
                    :value="formatCount(summary.today)"
                    :caption="`Yesterday: ${formatCount(summary.yesterday)}`"
                    icon="clock"
                />
                <AppStatTile
                    label="This month"
                    :value="formatCount(summary.month)"
                    :caption="`Last month: ${formatCount(summary.last_month)}`"
                    icon="calendar"
                />
                <AppStatTile
                    label="This quarter"
                    :value="formatCount(summary.quarter)"
                    caption="Quarter to date"
                    icon="analytics"
                />
                <AppStatTile
                    label="This year"
                    :value="formatCount(summary.year)"
                    caption="Year to date"
                    icon="trend-up"
                />
                <AppStatTile
                    label="All time"
                    :value="formatCount(summary.all_time)"
                    caption="Shown in the site footer"
                    icon="eye"
                />
            </div>

            <!-- Wrapped: the strip's own negative margin would cancel the gap below it. -->
            <div>
                <AppTabs v-model="view" :tabs="tabs" aria-label="Visitors per" variant="underline" />
            </div>

            <AppCard :title="current.title">
                <template #action>
                    <div class="w-48">
                        <AppInput
                            v-if="view === 'day'"
                            v-model="month"
                            type="month"
                            label="Month"
                            :min="limits.month_min"
                            :max="limits.month_max"
                        />
                        <AppSelect
                            v-else-if="view === 'month' || view === 'quarter'"
                            v-model="year"
                            label="Year"
                            :options="yearOptions"
                        />
                    </div>
                </template>

                <div class="mb-5 grid gap-3 text-sm min-[26rem]:grid-cols-3">
                    <div>
                        <p class="text-xs text-csc-ink-subtle">Total</p>
                        <p class="text-lg font-semibold text-csc-ink tabular-nums">{{ formatCount(total) }}</p>
                    </div>
                    <div>
                        <p class="text-xs text-csc-ink-subtle">{{ averageLabel }}</p>
                        <p class="text-lg font-semibold text-csc-ink tabular-nums">
                            {{ average.toLocaleString('en-PH', { maximumFractionDigits: 1 }) }}
                        </p>
                    </div>
                    <div>
                        <p class="text-xs text-csc-ink-subtle">Busiest</p>
                        <p class="text-lg font-semibold text-csc-ink">
                            {{ busiest ? busiest.label : '—' }}
                        </p>
                    </div>
                </div>

                <AppTrendChart
                    :rows="current.rows"
                    value-label="Visitors"
                    empty-text="No visits recorded in this period."
                />

                <div class="mt-5 overflow-x-auto">
                    <table class="data-table w-full text-left text-sm">
                        <thead class="border-b border-csc-line text-2xs uppercase">
                            <tr>
                                <th scope="col" class="px-3 py-2 font-semibold text-csc-ink-muted">{{ current.period }}</th>
                                <th scope="col" class="px-3 py-2 text-right font-semibold text-csc-ink-muted">Visitors</th>
                                <th scope="col" class="hidden px-3 py-2 font-semibold text-csc-ink-muted sm:table-cell">Share</th>
                            </tr>
                        </thead>
                        <tbody class="divide-y divide-csc-line">
                            <tr v-for="row in [...current.rows].reverse()" :key="row.key">
                                <td class="px-3 py-2 text-csc-ink-muted">{{ row.label }}</td>
                                <td class="px-3 py-2 text-right font-medium text-csc-ink tabular-nums">
                                    {{ formatCount(row.value) }}
                                </td>
                                <td class="hidden px-3 py-2 sm:table-cell">
                                    <div class="flex items-center gap-2">
                                        <div class="h-1.5 w-32 overflow-hidden rounded-full bg-csc-mist" aria-hidden="true">
                                            <div class="h-full rounded-full bg-csc-blue" :style="{ width: `${share(row.value)}%` }" />
                                        </div>
                                        <span class="text-xs text-csc-ink-subtle tabular-nums">
                                            {{ share(row.value).toFixed(1) }}%
                                        </span>
                                    </div>
                                </td>
                            </tr>
                        </tbody>
                        <tfoot class="border-t border-csc-line">
                            <tr>
                                <th scope="row" class="px-3 py-2 font-semibold text-csc-ink">Total</th>
                                <td class="px-3 py-2 text-right font-semibold text-csc-ink tabular-nums">
                                    {{ formatCount(total) }}
                                </td>
                                <td class="hidden sm:table-cell" />
                            </tr>
                        </tfoot>
                    </table>
                </div>
            </AppCard>

            <!-- After the figures: it explains them, and only a first reader needs it. -->
            <AppAlert tone="info" title="How visitors are counted">
                A visitor is counted once per browser session — refreshing a page or moving between
                pages does not add to it. Days follow Philippine time.
                <template v-if="summary.tracking_since">
                    Daily figures begin on <strong>{{ summary.tracking_since }}</strong>.
                </template>
                <template v-if="summary.untracked > 0">
                    {{ formatCount(summary.untracked) }} earlier visits are part of the all-time total but
                    were counted before visits were recorded by day, so they appear in no period above.
                </template>
            </AppAlert>
        </div>
    </AuthenticatedLayout>
</template>
