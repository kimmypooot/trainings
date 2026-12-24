<script setup>
import { computed, ref, watch } from 'vue';
import { Head } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppButton from '@/Components/AppButton.vue';
import AppCard from '@/Components/AppCard.vue';
import AppInput from '@/Components/AppInput.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppPagination from '@/Components/AppPagination.vue';
import { useFilters, filteringClass } from '@/useFilters';

const props = defineProps({
    logs: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    modules: { type: Array, default: () => [] },
});

const search = ref(props.filters.search ?? '');
const module = ref(props.filters.module ?? '');

// `modules` is the dropdown's own list of every module that has ever logged
// anything — narrowing the log must not narrow the way back out.
const { filtering, apply } = useFilters({
    url: '/admin/activity',
    only: ['logs', 'filters'],
    query: () => ({
        search: search.value || undefined,
        module: module.value || undefined,
    }),
});

// Typing waits for a pause; picking a module is a click.
watch(search, () => apply());
watch(module, () => apply({ immediate: true }));

const filtered = computed(() => Boolean(search.value || module.value));

const clearFilters = () => {
    search.value = '';
    module.value = '';
};

// The properties blob is diagnostic detail, not something to read at a glance —
// it stays folded until asked for.
const expanded = ref(new Set());

const toggle = (id) => {
    const next = new Set(expanded.value);
    next.has(id) ? next.delete(id) : next.add(id);
    expanded.value = next;
};
</script>

<template>
    <Head title="Activity Log" />

    <AuthenticatedLayout title="Activity Log" current="admin-activity">
        <div class="mx-auto max-w-7xl space-y-5">
            <p class="text-sm leading-relaxed text-csc-ink-muted">
                Every decision recorded by the system, newest first. Read-only.
            </p>

            <div class="rounded-xl border border-csc-line bg-white p-4 shadow-sm sm:p-5">
                <div class="flex flex-col gap-3 sm:flex-row sm:flex-wrap lg:flex-nowrap">
                    <AppInput
                        v-model="search"
                        label=""
                        aria-label="Search the activity log"
                        placeholder="Description, action, or who did it…"
                        type="search"
                        class="min-w-0 flex-1 sm:min-w-56"
                    />
                    <AppSelect
                        v-model="module"
                        label=""
                        aria-label="Filter by area"
                        placeholder="All areas"
                        :options="modules"
                        class="sm:w-56"
                    />
                    <AppButton v-if="filtered" variant="ghost" icon="close" @click="clearFilters">
                        Clear filters
                    </AppButton>
                </div>
            </div>

            <!--
                 The results dim while a filtered visit is out. The controls above stay
                 live — narrowing further mid-request is the normal thing to do — but
                 these rows are already superseded, so they stop taking clicks until
                 they have been redrawn.
            -->
            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <h2 class="sr-only">Entries</h2>

                <AppCard v-if="!logs.data.length" :padded="false">
                    <AppEmptyState
                        :title="filtered ? 'No entries match' : 'Nothing recorded yet'"
                        :description="
                            filtered
                                ? 'Clear the filters to see the whole trail.'
                                : 'Decisions taken in the system will appear here as they happen.'
                        "
                        icon="clipboard"
                    >
                        <template v-if="filtered" #action>
                            <AppButton variant="ghost" size="sm" @click="clearFilters">Clear filters</AppButton>
                        </template>
                    </AppEmptyState>
                </AppCard>

                <ul v-if="logs.data.length" class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                    <li
                        v-for="log in logs.data"
                        :key="log.id"
                        class="p-4 transition-colors duration-150 first:rounded-t-xl last:rounded-b-xl hover:bg-csc-blue-tint/40 sm:px-5"
                    >
                        <div class="grid gap-2 lg:grid-cols-[minmax(0,1fr)_16rem] lg:gap-6">
                            <div class="min-w-0 wrap-anywhere">
                                <p class="text-sm leading-relaxed text-csc-ink">{{ log.description || log.action }}</p>
                                <p class="mt-1 text-xs text-csc-ink-subtle">
                                    By <span class="font-medium text-csc-ink-muted">{{ log.actor }}</span>
                                    <template v-if="log.ip_address">
                                        from <span class="font-mono">{{ log.ip_address }}</span>
                                    </template>
                                </p>
                            </div>
                            <div class="flex min-w-0 flex-wrap gap-x-3 gap-y-0.5 text-xs wrap-anywhere text-csc-ink-subtle lg:block">
                                <p class="text-csc-ink-muted tabular-nums">{{ log.at }}</p>
                                <p class="font-mono lg:mt-0.5">{{ log.action }}</p>
                                <p v-if="log.subject" class="lg:mt-0.5">{{ log.subject }}</p>
                            </div>
                        </div>

                        <template v-if="log.properties">
                            <button
                                type="button"
                                class="mt-1.5 rounded py-1 text-xs font-medium text-csc-blue underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                :aria-expanded="expanded.has(log.id)"
                                @click="toggle(log.id)"
                            >
                                {{ expanded.has(log.id) ? 'Hide details' : 'Details' }}
                            </button>
                            <pre
                                v-if="expanded.has(log.id)"
                                class="mt-1.5 rounded-lg bg-csc-mist p-3 text-xs wrap-anywhere whitespace-pre-wrap text-csc-ink"
                            >{{ JSON.stringify(log.properties, null, 2) }}</pre>
                        </template>
                    </li>
                </ul>

                <AppPagination :pagination="logs" label="entries" class="pt-1" />
            </div>
        </div>
    </AuthenticatedLayout>
</template>
