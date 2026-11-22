<script setup>
import { ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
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

const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;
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

            <div class="grid gap-3 sm:grid-cols-2" :class="offices.length ? 'xl:grid-cols-5' : 'xl:grid-cols-4'">
                <AppInput
                    v-model="search"
                    label=""
                    type="search"
                    placeholder="Search by name, email, agency, or position…"
                    aria-label="Search participants"
                    class="xl:col-span-2"
                />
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

            <div class="flex items-center justify-between gap-3">
                <p class="text-sm text-csc-ink-subtle">{{ plural(participants.total, 'participant') }}</p>
                <AppButton
                    :href="exportUrl"
                    external
                    variant="ghost"
                    icon="download"
                    class="shrink-0"
                    :loading="downloading === exportUrl"
                    @click.prevent="start(exportUrl)"
                >
                    Export
                </AppButton>
            </div>

            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <AppCard v-if="!participants.data.length" :padded="false">
                    <AppEmptyState
                        title="No one found"
                        description="Participants appear here once they have attended a Supervisory Development Course."
                        icon="shield"
                    />
                </AppCard>

                <template v-else>
                    <div class="hidden overflow-x-auto rounded-xl border border-csc-line bg-white lg:block">
                        <table class="data-table w-full text-left text-sm">
                            <thead class="border-b border-csc-line bg-csc-blue-tint/60 text-xs uppercase">
                                <tr>
                                    <th scope="col" class="px-5 py-3 font-semibold text-csc-ink-muted">Participant</th>
                                    <th scope="col" class="px-5 py-3 font-semibold text-csc-ink-muted">Position &amp; Agency</th>
                                    <th scope="col" class="px-5 py-3 font-semibold text-csc-ink-muted">SDC Runs Attended</th>
                                </tr>
                            </thead>
                            <tbody class="divide-y divide-csc-line">
                                <tr v-for="person in participants.data" :key="person.id" class="align-top">
                                    <td class="px-5 py-3.5">
                                        <Link
                                            :href="`/admin/participants/${person.id}`"
                                            class="font-medium text-csc-blue hover:underline"
                                        >
                                            {{ person.name }}
                                        </Link>
                                        <p class="mt-0.5 text-xs text-csc-ink-subtle">{{ person.email }}</p>
                                        <p v-if="person.field_office" class="mt-0.5 text-xs text-csc-ink-subtle">
                                            {{ person.field_office }}
                                        </p>
                                    </td>
                                    <td class="px-5 py-3.5 text-csc-ink-muted">
                                        <p>{{ person.position || '—' }}</p>
                                        <p v-if="person.salary_grade" class="mt-0.5 text-xs text-csc-ink-subtle">
                                            {{ person.salary_grade }}
                                        </p>
                                        <p class="mt-0.5 text-xs text-csc-ink-subtle">{{ person.agency }}</p>
                                    </td>
                                    <td class="px-5 py-3.5">
                                        <ul class="space-y-2">
                                            <li v-for="item in person.trainings" :key="item.registration_id">
                                                <p class="font-medium text-csc-ink">{{ item.title }}</p>
                                                <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                                    {{ formatDateRange(item.starts_at, item.ends_at) }} ·
                                                    {{ item.status_label }}
                                                    <template v-if="item.certificate">
                                                        · Certificate {{ item.certificate }}
                                                    </template>
                                                </p>
                                            </li>
                                        </ul>
                                    </td>
                                </tr>
                            </tbody>
                        </table>
                    </div>

                    <ul class="space-y-3 lg:hidden">
                        <li
                            v-for="person in participants.data"
                            :key="person.id"
                            class="rounded-xl border border-csc-line bg-white p-4"
                        >
                            <Link :href="`/admin/participants/${person.id}`" class="font-medium text-csc-blue">
                                {{ person.name }}
                            </Link>
                            <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                {{ [person.position, person.salary_grade].filter(Boolean).join(' · ') }}
                            </p>
                            <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                {{ [person.agency, person.field_office].filter(Boolean).join(' · ') }}
                            </p>

                            <ul class="mt-3 space-y-2 border-t border-csc-line pt-3">
                                <li v-for="item in person.trainings" :key="item.registration_id">
                                    <p class="text-sm font-medium text-csc-ink">{{ item.title }}</p>
                                    <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                        {{ formatDateRange(item.starts_at, item.ends_at) }} · {{ item.status_label }}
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
