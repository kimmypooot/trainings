<script setup>
import { computed } from 'vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppTrendChart from '@/Components/AppTrendChart.vue';
import { formatMoney, formatMoneyCompact } from '@/charts';
import { useDownload } from '@/useDownload';

/**
 * The money side of a report.
 *
 * Verified payments only; a promissory note is verified but no money arrived,
 * so it is counted apart. The PRIME-HRM discount gets its own line — the whole
 * point of the report is that assessed and collected never blur.
 *
 * The money is a short statement rather than a chart or a row of tiles: the
 * fees assessed, less the discount, is what was collected, and written as a sum
 * it can be checked. The three figures beside it are outside that sum.
 */
const props = defineProps({
    revenue: { type: Object, required: true },
    /** Absolute download URL, matching the report's scope. */
    exportUrl: { type: String, required: true },
    /**
     * Verified revenue per month inside the period, when the report spans
     * more than one month. Absent for a single-training report.
     */
    trend: { type: Array, default: null },
});

const { downloading, start } = useDownload();

const money = formatMoney;

// Not part of the sum. Each takes its tone only when there is something to act on.
const outside = computed(() => {
    const { promissory = 0, promissory_count = 0, pending_count = 0, rejected_count = 0 } = props.revenue;
    const flag = (on, tone, icon) => (on ? { tone, icon } : { tone: 'text-csc-ink', icon: null });

    return [
        {
            label: 'On promissory note',
            note: promissory_count ? `${promissory_count} outstanding, no money yet` : 'None outstanding',
            value: money(promissory),
            ...flag(promissory_count > 0, 'text-warning', 'clock'),
        },
        {
            label: 'Awaiting verification',
            note: 'Claims, not yet money',
            value: pending_count,
            ...flag(pending_count > 0, 'text-warning', 'clock'),
        },
        {
            label: 'Rejected',
            note: 'Sent back to the participant',
            value: rejected_count,
            ...flag(rejected_count > 0, 'text-danger', 'close'),
        },
    ];
});

const trendRows = computed(() =>
    (props.trend ?? []).map((row) => ({ label: row.label, value: row.collected }))
);
</script>

<template>
    <AppCard
        title="Revenue"
        subtitle="Verified payments only. A pending payment is a claim, not money."
    >
        <template #action>
            <AppButton
                :href="exportUrl"
                variant="ghost"
                size="sm"
                icon="download"
                external
                :loading="downloading === exportUrl"
                @click.prevent="start(exportUrl)"
            >
                Download (CSV)
            </AppButton>
        </template>

        <div class="grid gap-5 lg:grid-cols-[minmax(0,1.3fr)_minmax(0,1fr)] lg:gap-8">
            <dl class="rounded-xl bg-csc-blue-tint/50 p-4 text-sm sm:p-5">
                <div class="flex items-baseline justify-between gap-4 pb-3">
                    <dt class="text-csc-ink-muted">Assessed</dt>
                    <dd class="font-semibold text-csc-ink tabular-nums">{{ money(revenue.gross ?? 0) }}</dd>
                </div>
                <div class="flex items-baseline justify-between gap-4 pb-3">
                    <dt class="text-csc-ink-muted">Less PRIME-HRM discount</dt>
                    <dd class="font-semibold text-csc-ink tabular-nums">− {{ money(revenue.discount ?? 0) }}</dd>
                </div>
                <div class="flex flex-wrap items-baseline justify-between gap-x-4 gap-y-1 border-t-2 border-csc-blue/20 pt-3">
                    <dt class="font-semibold text-csc-ink">
                        Collected
                        <span class="block text-xs font-normal text-csc-ink-subtle">Money that arrived</span>
                    </dt>
                    <dd
                        class="text-2xl font-bold tabular-nums sm:text-3xl"
                        :class="revenue.collected > 0 ? 'text-success' : 'text-csc-ink'"
                    >
                        {{ money(revenue.collected ?? 0) }}
                    </dd>
                </div>
            </dl>

            <dl class="divide-y divide-csc-line text-sm">
                <div v-for="line in outside" :key="line.label" class="flex items-center justify-between gap-4 py-3 first:pt-0 last:pb-0">
                    <dt class="text-csc-ink-muted">
                        {{ line.label }}
                        <span class="block text-xs text-csc-ink-subtle">{{ line.note }}</span>
                    </dt>
                    <dd
                        class="flex items-center gap-1.5 text-base font-semibold whitespace-nowrap tabular-nums"
                        :class="line.tone"
                    >
                        <AppIcon v-if="line.icon" :name="line.icon" size="sm" class="shrink-0" />
                        {{ line.value }}
                    </dd>
                </div>
            </dl>
        </div>

        <!--
            The money earned month by month inside the period, so an annual view
            shows the seasonal shape rather than one lump. A time series, so it
            is drawn as one — a stack of bars answers "which month was biggest"
            and this answers "what does the year look like", which is the
            question an annual report is actually asked.
        -->
        <!-- One month is one dot, and the statement above has already given its figure. -->
        <div v-if="trendRows.length > 1" class="mt-5 border-t border-csc-line pt-5">
            <p class="mb-3 text-sm font-semibold text-csc-ink">Collected by month</p>
            <AppTrendChart
                :rows="trendRows"
                value-label="Collected"
                :format="formatMoney"
                :tick-format="formatMoneyCompact"
                :height="150"
                empty-text="No verified payments in this period."
            />
        </div>

        <!-- Which participants, by name — the question the office asks. -->
        <div v-if="revenue.discounted?.length" class="mt-5 border-t border-csc-line pt-4">
            <p class="text-xs font-semibold text-csc-ink">
                PRIME-HRM discount granted to {{ revenue.discounted_count }} participant{{ revenue.discounted_count === 1 ? '' : 's' }}
            </p>
            <ul class="mt-2 divide-y divide-csc-line text-sm">
                <li
                    v-for="row in revenue.discounted"
                    :key="row.id"
                    class="flex flex-col gap-1 py-2.5 sm:flex-row sm:items-baseline sm:justify-between sm:gap-6"
                >
                    <p class="min-w-0 text-csc-ink">
                        {{ row.participant }}
                        <span class="block font-mono text-xs text-csc-ink-subtle">OR {{ row.or_number ?? '—' }}</span>
                    </p>
                    <p class="shrink-0 text-csc-ink-muted tabular-nums sm:text-right">
                        {{ money(row.gross) }} − {{ money(row.discount) }} =
                        <span class="font-semibold text-csc-ink">{{ money(row.net) }}</span>
                    </p>
                </li>
            </ul>
        </div>
    </AppCard>
</template>
