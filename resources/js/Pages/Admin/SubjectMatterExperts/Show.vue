<script setup>
/**
 * One expert's record, their assignments, and how participants have rated them.
 *
 * The per-criterion breakdown is the useful half: an expert whose overall 4.2
 * is made of 4.8 on expertise and 3.4 on pacing is a coaching conversation, not
 * a scheduling decision, and an average alone hides that.
 */
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import { formatDateRange } from '@/dateRange';

const props = defineProps({
    expert: { type: Object, required: true },
    assignments: { type: Array, required: true },
    summary: { type: Object, required: true },
    criteria: { type: Array, required: true },
    scale: { type: Array, required: true },
});

// Each run beside what participants made of it, when anyone has said.
const runs = computed(() =>
    props.assignments.map((assignment) => ({
        ...assignment,
        rated: props.summary.trainings.find((row) => row.id === assignment.id) ?? null,
    }))
);

const format = (value) => (value === null || value === undefined ? '—' : value.toFixed(2));
</script>

<template>
    <Head :title="expert.name" />

    <AuthenticatedLayout :title="expert.name" current="admin-smes">
        <div class="mx-auto max-w-7xl space-y-5">
            <Link
                href="/admin/smes"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep"
            >
                <AppIcon name="chevron-left" size="sm" />
                Subject Matter Experts
            </Link>

            <AppCard>
                <div class="flex flex-col gap-3 sm:flex-row sm:items-start sm:justify-between">
                    <div>
                        <h2 class="text-xl font-semibold tracking-tight text-csc-blue">{{ expert.name }}</h2>
                        <p class="mt-0.5 text-sm text-csc-ink-muted">
                            {{ expert.position || 'Resource person' }}<template v-if="expert.organization">, {{ expert.organization }}</template>
                        </p>
                        <div v-if="!expert.is_active" class="mt-2 flex flex-wrap items-center gap-2">
                            <AppBadge status="cancelled" label="Inactive" />
                            <span class="text-xs text-csc-ink-subtle">Cannot be assigned to new trainings.</span>
                        </div>
                    </div>
                    <AppButton :href="expert.edit_url" variant="ghost" size="sm" icon="pencil">
                        Edit
                    </AppButton>
                </div>

                <dl
                    v-if="expert.email || expert.contact_number || expert.expertise"
                    class="mt-5 grid gap-x-8 gap-y-4 border-t border-csc-line pt-5 text-sm wrap-anywhere sm:grid-cols-2 lg:grid-cols-4"
                >
                    <div v-if="expert.email">
                        <dt class="text-xs text-csc-ink-subtle">Email</dt>
                        <dd class="text-csc-ink">{{ expert.email }}</dd>
                    </div>
                    <div v-if="expert.contact_number">
                        <dt class="text-xs text-csc-ink-subtle">Contact</dt>
                        <dd class="text-csc-ink">{{ expert.contact_number }}</dd>
                    </div>
                    <div v-if="expert.expertise" class="sm:col-span-2">
                        <dt class="text-xs text-csc-ink-subtle">Areas of expertise</dt>
                        <dd class="text-csc-ink">{{ expert.expertise }}</dd>
                    </div>
                </dl>
            </AppCard>

            <div class="grid grid-cols-2 gap-3 sm:grid-cols-3 max-sm:[&>:last-child]:col-span-2">
                <AppStatTile label="Trainings" :value="expert.trainings_count" icon="calendar" />
                <AppStatTile label="Evaluations" :value="summary.responses" icon="clipboard" />
                <!--
                    The one figure here that is a verdict rather than a count,
                    so it is the one that carries a tone. Four and above is the
                    band the office treats as good; below three is the one worth
                    a conversation. An expert with no responses yet gets neither.
                -->
                <AppStatTile
                    label="Overall Rating"
                    :value="format(summary.average)"
                    icon="analytics"
                    :tone="
                        summary.responses === 0
                            ? 'brand'
                            : summary.average >= 4
                              ? 'success'
                              : summary.average >= 3
                                ? 'warning'
                                : 'danger'
                    "
                    :caption="summary.responses === 0 ? 'No responses yet' : 'Out of 5'"
                />
            </div>

            <div class="grid items-start gap-5 xl:grid-cols-2">
            <AppCard
                title="Ratings by criterion"
                :subtitle="`Mean of ${summary.responses} evaluation${summary.responses === 1 ? '' : 's'}, on a scale of 1 to 5.`"
            >
                <AppEmptyState
                    v-if="!summary.responses"
                    compact
                    icon="analytics"
                    title="No evaluations yet"
                    description="Ratings appear once participants evaluate a training day this expert delivered."
                />
                <ul v-else class="divide-y divide-csc-line">
                    <li
                        v-for="criterion in criteria"
                        :key="criterion.key"
                        class="py-3 first:pt-0 last:pb-0"
                    >
                        <div class="flex items-baseline justify-between gap-4">
                            <p class="text-sm text-csc-ink">{{ criterion.statement }}</p>
                            <p class="shrink-0 text-sm font-semibold text-csc-ink">
                                {{ format(summary.criteria[criterion.key]) }}
                            </p>
                        </div>
                        <!--
                            The bar is a second encoding of the number beside
                            it, never the only one — it is aria-hidden for that
                            reason.
                        -->
                        <div class="mt-2 h-1.5 overflow-hidden rounded-full bg-csc-blue-tint" aria-hidden="true">
                            <div
                                class="h-full rounded-full bg-csc-blue"
                                :style="{ width: `${(summary.criteria[criterion.key] / 5) * 100}%` }"
                            />
                        </div>
                    </li>
                </ul>
            </AppCard>

            <AppCard title="Trainings delivered">
                <AppEmptyState
                    v-if="!assignments.length"
                    compact
                    icon="calendar"
                    title="Not yet assigned"
                    description="Assign this expert from a training's form."
                />
                <ul v-else class="divide-y divide-csc-line">
                    <li
                        v-for="assignment in runs"
                        :key="assignment.id"
                        class="flex flex-col gap-2 py-3 first:pt-0 last:pb-0 sm:flex-row sm:items-center sm:justify-between"
                    >
                        <div class="min-w-0">
                            <p class="text-sm font-medium text-csc-ink">{{ assignment.title }}</p>
                            <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                {{ formatDateRange(assignment.starts_at, assignment.ends_at) }},
                                {{ assignment.status_label }}
                                <span class="font-mono">({{ assignment.training_code }})</span>
                            </p>
                            <p v-if="assignment.topic" class="mt-0.5 text-xs text-csc-ink-muted">
                                Topic: {{ assignment.topic }}
                            </p>
                        </div>
                        <div class="flex shrink-0 items-baseline gap-4 sm:block sm:text-right">
                            <p v-if="assignment.rated" class="text-sm font-semibold text-csc-ink tabular-nums">
                                {{ format(assignment.rated.average) }}
                                <span class="text-xs font-normal text-csc-ink-subtle">
                                    from {{ assignment.rated.responses }}
                                </span>
                            </p>
                            <Link
                                :href="assignment.results_url"
                                class="rounded text-xs font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            >
                                Results<span class="sr-only"> for {{ assignment.title }}</span>
                            </Link>
                        </div>
                    </li>
                </ul>
            </AppCard>
            </div>
        </div>
    </AuthenticatedLayout>
</template>
