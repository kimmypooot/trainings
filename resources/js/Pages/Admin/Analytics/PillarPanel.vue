<script setup>
import { computed } from 'vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import { formatCount } from '@/charts';
import { useDownload } from '@/useDownload';

/**
 * Civil servants trained per training pillar — the figure the Civil Service
 * Institute asks the office to report.
 *
 * A table rather than a chart: this is read off and copied into somebody
 * else's form, and four exact numbers per row are what that takes. The rows
 * come from App\Support\PillarReport, which the download uses too.
 *
 * The total of "civil servants" is deliberately not a column sum: somebody
 * who finished a Leadership run and a Digital Enablement run is one civil
 * servant, counted under both pillars. The server sends that figure as
 * `uniqueTrained`, so the footer can state it honestly.
 */
const props = defineProps({
    rows: { type: Array, required: true },
    uniqueTrained: { type: Number, required: true },
    /** Absolute download URL, matching the report's scope. */
    exportUrl: { type: String, required: true },
});

const { downloading, start } = useDownload();

const totals = computed(() => ({
    trainings: props.rows.reduce((sum, row) => sum + row.trainings, 0),
    completions: props.rows.reduce((sum, row) => sum + row.completions, 0),
}));
</script>

<template>
    <AppCard
        title="By Training Pillar"
        subtitle="Counts participants whose registration is marked Completed. A civil servant who finished two runs under one pillar counts once in that pillar."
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

        <!--
            Four exact columns people copy from, so it stays a table and fits a
            phone by shortening its padding and wrapping its headings.
        -->
        <div>
            <table class="data-table w-full text-left text-sm [&_:where(td,th):not(:first-child)]:max-sm:text-xs">
                <thead class="border-b border-csc-line text-xs">
                    <tr class="align-bottom">
                        <th scope="col" class="py-2 pr-3 font-semibold text-csc-ink-muted sm:pr-4">Training Pillar</th>
                        <th scope="col" class="py-2 pr-3 text-right font-semibold text-csc-ink-muted sm:pr-4">Trainings</th>
                        <th scope="col" class="py-2 pr-3 text-right font-semibold text-csc-ink-muted sm:pr-4">Completions</th>
                        <th scope="col" class="py-2 text-right font-semibold text-csc-ink-muted">Civil Servants Trained</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-csc-line">
                    <tr v-for="row in rows" :key="row.pillar">
                        <td
                            class="py-2.5 pr-4"
                            :class="row.pillar === 'Not specified' ? 'text-csc-ink-subtle italic' : 'font-medium text-csc-ink'"
                        >
                            {{ row.pillar }}
                        </td>
                        <td class="py-2.5 pr-4 text-right text-csc-ink-muted tabular-nums">{{ formatCount(row.trainings) }}</td>
                        <td class="py-2.5 pr-4 text-right text-csc-ink-muted tabular-nums">{{ formatCount(row.completions) }}</td>
                        <td class="py-2.5 text-right font-semibold text-csc-ink tabular-nums">{{ formatCount(row.civil_servants) }}</td>
                    </tr>
                </tbody>
                <tfoot class="border-t-2 border-csc-line">
                    <tr>
                        <th scope="row" class="py-2.5 pr-4 font-semibold text-csc-ink">Total</th>
                        <td class="py-2.5 pr-4 text-right font-semibold text-csc-ink tabular-nums">{{ formatCount(totals.trainings) }}</td>
                        <td class="py-2.5 pr-4 text-right font-semibold text-csc-ink tabular-nums">{{ formatCount(totals.completions) }}</td>
                        <td class="py-2.5 text-right font-bold text-csc-blue tabular-nums">{{ formatCount(uniqueTrained) }}</td>
                    </tr>
                </tfoot>
            </table>
        </div>

        <p
            v-if="rows.some((row) => row.pillar === 'Not specified')"
            class="mt-3 text-xs text-csc-ink-subtle"
        >
            “Not specified” is trainings with no pillar set, mostly runs created before the field existed.
            Set one on the training's edit form to move its participants into the right row.
        </p>
    </AppCard>
</template>
