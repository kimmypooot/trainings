<script setup>
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppInput from '@/Components/AppInput.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import { useFilters, filteringClass } from '@/useFilters';
import { useDownload } from '@/useDownload';
import { formatDateRange } from '@/dateRange';

const props = defineProps({
    participants: { type: Object, required: true },
    filters: { type: Object, required: true },
    stats: { type: Object, required: true },
    trainings: { type: Array, default: () => [] },
    years: { type: Array, default: () => [] },
    offices: { type: Array, default: () => [] },
    scopedTo: { type: String, default: null },
    exportUrl: { type: String, required: true },
});

const search = ref(props.filters.search ?? '');
const training = ref(props.filters.training ?? '');
const year = ref(props.filters.year ?? '');
const office = ref(props.filters.office ?? '');

/*
 * `stats` and the dropdown options describe the whole register, so narrowing
 * must not narrow them; `exportUrl` moves with the filters because the
 * download is meant to be the people on screen.
 */
const { filtering } = useFilters({
    url: '/admin/supervisory-monitoring',
    only: ['participants', 'filters', 'exportUrl'],
    watch: [search, training, year, office],
    query: () => ({
        search: search.value || undefined,
        training: training.value || undefined,
        year: year.value || undefined,
        office: office.value || undefined,
    }),
});

const { downloading, start } = useDownload();

const filtered = computed(() => Boolean(search.value || training.value || year.value || office.value));

const clearFilters = () => {
    for (const filter of [search, training, year, office]) filter.value = '';
};
</script>

<template>
    <Head title="SDC Monitoring" />

    <AuthenticatedLayout title="Supervisory Development Course Monitoring" current="admin-supervisory">
        <div class="mx-auto max-w-7xl space-y-5">
            <AppAlert v-if="scopedTo" tone="info">
                Showing participants of <strong>{{ scopedTo }}</strong> only.
            </AppAlert>

            <p class="text-sm text-csc-ink-muted">
                Everyone who has attended a Supervisory Development Course, with every run they attended. A
                participant counts once they were present on at least one day, or their registration was
                completed.
            </p>

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-4">
                <AppStatTile label="Participants" :value="stats.participants" icon="users" caption="Attended at least one SDC" />
                <AppStatTile label="Attendances" :value="stats.attendances" icon="shield" caption="SDC runs attended, all time" />
                <AppStatTile label="Attendances This Year" :value="stats.this_year" icon="calendar" caption="Runs starting this year" />
                <AppStatTile label="Runs" :value="stats.runs" icon="list" caption="SDC runs with attendance" />
            </div>

            <div class="space-y-3 rounded-xl border border-csc-line bg-white p-4 shadow-sm sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row">
                    <AppInput
                        v-model="search"
                        label=""
                        type="search"
                        placeholder="Search by name, email, agency, or position…"
                        aria-label="Search participants"
                        class="min-w-0 flex-1"
                    />
                    <div class="flex gap-2">
                        <AppButton v-if="filtered" variant="ghost" icon="close" @click="clearFilters">
                            Clear filters
                        </AppButton>
                        <AppButton
                            :href="exportUrl"
                            external
                            variant="ghost"
                            icon="download"
                            :loading="downloading === exportUrl"
                            @click.prevent="start(exportUrl)"
                        >
                            Export
                        </AppButton>
                    </div>
                </div>
                <div class="grid gap-3" :class="offices.length ? 'sm:grid-cols-3' : 'sm:grid-cols-2'">
                    <AppSelect v-model="training" label="" aria-label="Filter by run" placeholder="All runs" :options="trainings" />
                    <AppSelect v-model="year" label="" aria-label="Filter by year" placeholder="All years" :options="years" />
                    <AppSelect
                        v-if="offices.length"
                        v-model="office"
                        label=""
                        aria-label="Filter by field office"
                        placeholder="All field offices"
                        :options="offices"
                    />
                </div>
            </div>

            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <h2 class="sr-only">Participants</h2>

                <AppCard v-if="!participants.data.length" :padded="false">
                    <AppEmptyState
                        :title="filtered ? 'No one matches these filters' : 'No one has attended an SDC yet'"
                        :description="
                            filtered
                                ? 'Clear the filters to see everyone on the register.'
                                : 'Participants appear here once they have attended a Supervisory Development Course.'
                        "
                        icon="shield"
                    >
                        <template v-if="filtered" #action>
                            <AppButton variant="ghost" size="sm" @click="clearFilters">Clear filters</AppButton>
                        </template>
                    </AppEmptyState>
                </AppCard>

                <template v-else>
                    <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                        <li
                            v-for="person in participants.data"
                            :key="person.id"
                            class="grid gap-4 p-4 sm:px-5 lg:grid-cols-[minmax(0,1fr)_minmax(0,1.3fr)] lg:gap-8"
                        >
                            <div class="min-w-0 text-xs wrap-anywhere text-csc-ink-subtle">
                                <Link
                                    :href="`/admin/participants/${person.id}`"
                                    class="rounded text-sm font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                >
                                    {{ person.name }}
                                </Link>
                                <p class="mt-0.5">{{ person.email }}</p>
                                <p class="mt-1.5 text-sm text-csc-ink">{{ person.agency || 'No agency on file' }}</p>
                                <p v-if="person.position || person.salary_grade" class="mt-0.5">
                                    {{ [person.position, person.salary_grade].filter(Boolean).join(', ') }}
                                </p>
                                <p v-if="person.field_office" class="mt-0.5 flex items-start gap-1 text-csc-ink-muted">
                                    <AppIcon name="building" size="sm" class="shrink-0" />
                                    {{ person.field_office }}
                                </p>
                            </div>

                            <!-- The runs down a rule, oldest first as the server sends them. -->
                            <ul
                                class="space-y-3 border-l-2 border-csc-blue/20 pl-4"
                                :aria-label="`SDC runs attended by ${person.name}`"
                            >
                                <li v-for="item in person.trainings" :key="item.registration_id" class="min-w-0 text-xs wrap-anywhere">
                                    <p class="text-sm font-medium text-csc-ink">{{ item.title }}</p>
                                    <p class="mt-0.5 text-csc-ink-subtle">
                                        {{ formatDateRange(item.starts_at, item.ends_at) }}, {{ item.status_label.toLowerCase() }}
                                    </p>
                                    <p
                                        class="mt-1 flex items-start gap-1.5"
                                        :class="item.certificate ? 'font-medium text-success' : 'text-csc-ink-subtle'"
                                    >
                                        <AppIcon name="certificate" size="sm" class="shrink-0" />
                                        {{ item.certificate ? `Certificate ${item.certificate}` : 'No certificate released' }}
                                    </p>
                                </li>
                            </ul>
                        </li>
                    </ul>

                    <AppPagination :pagination="participants" label="participants" class="pt-2" />
                </template>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
