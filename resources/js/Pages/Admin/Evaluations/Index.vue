<script setup>
/**
 * Every run that collects evaluations, with how much of the room replied.
 *
 * Response rate leads because it is the number that decides whether the
 * averages on the next screen mean anything.
 */
import { computed } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import { dateParts } from '@/dateRange';

const props = defineProps({
    trainings: { type: Array, required: true },
});

/*
 * The rows say how each run did; this says how the programme is doing.
 *
 * The overall rate is submissions over forms asked for across every run, not
 * the mean of the per-run rates — a two-person run at 100% would otherwise
 * count for as much as a two-hundred-person run at 40%, and the headline would
 * flatter the office exactly when it should not.
 *
 * Derived on the client because the page already holds every row; this list is
 * not paginated. If it grows a paginator these move to the controller.
 */
const summary = computed(() => {
    const submissions = props.trainings.reduce((total, run) => total + run.submissions, 0);
    const possible = props.trainings.reduce((total, run) => total + run.possible, 0);

    return {
        runs: props.trainings.length,
        submissions,
        possible,
        rate: possible > 0 ? Math.round((submissions / possible) * 100) : null,
        // Runs where nobody has replied at all. Distinct from a low rate: a
        // zero usually means the day codes were never handed out, which is a
        // fixable thing rather than a verdict on the session.
        silent: props.trainings.filter((run) => run.submissions === 0).length,
    };
});

const plural = (count, word) => `${count} ${word}${count === 1 ? '' : 's'}`;
</script>

<template>
    <Head title="Evaluations" />

    <AuthenticatedLayout title="Evaluations" current="admin-evaluations">
        <div class="mx-auto max-w-7xl space-y-5">
            <p class="text-sm leading-relaxed text-csc-ink-muted">
                How participants rated the subject matter experts on each run. A response rate is
                submissions received against one per participant per training day.
            </p>

            <AppCard v-if="!trainings.length" :padded="false">
                <AppEmptyState
                    icon="analytics"
                    title="No evaluations yet"
                    description="Assign subject matter experts to a training; participants are asked to evaluate them at the end of each training day."
                />
            </AppCard>

            <div v-else class="grid grid-cols-2 gap-3 sm:grid-cols-3">
                <AppStatTile label="Runs Evaluated" :value="summary.runs" icon="calendar" />
                <!--
                    The bands are about whether the averages on the next screen
                    can be trusted, which is what this page exists to tell you:
                    below half the room, a run's rating is a handful of opinions.
                -->
                <AppStatTile
                    label="Response Rate"
                    :value="summary.rate === null ? '—' : `${summary.rate}%`"
                    icon="analytics"
                    :caption="`${summary.submissions} of ${summary.possible} forms asked for`"
                    :tone="
                        summary.rate === null
                            ? 'brand'
                            : summary.rate >= 70
                              ? 'success'
                              : summary.rate >= 50
                                ? 'warning'
                                : 'danger'
                    "
                />
                <AppStatTile
                    label="No Responses"
                    :value="summary.silent"
                    icon="warning"
                    :tone="summary.silent > 0 ? 'warning' : 'success'"
                    :caption="summary.silent > 0 ? 'Check the day codes were shared' : 'Every run has replies'"
                />
            </div>

            <template v-if="trainings.length">
                <h2 class="sr-only">Runs</h2>
                <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                    <li
                        v-for="training in trainings"
                        :key="training.id"
                        class="grid gap-4 p-4 transition-colors duration-150 first:rounded-t-xl last:rounded-b-xl hover:bg-csc-blue-tint/40 sm:px-5 lg:grid-cols-[minmax(0,1fr)_15rem_auto] lg:items-center lg:gap-6"
                    >
                        <div class="flex min-w-0 gap-4">
                            <AppDateTile v-bind="dateParts(training.starts_at)" />
                            <div class="min-w-0 text-xs text-csc-ink-subtle">
                                <Link
                                    :href="training.url"
                                    class="rounded text-sm font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                >
                                    {{ training.title }}
                                </Link>
                                <p class="mt-0.5">{{ training.training_code }}, {{ training.starts_at }}, {{ training.status_label.toLowerCase() }}</p>
                                <!--
                                    The evaluated days are only worth spelling out
                                    where they differ from the run, which is exactly
                                    where somebody would otherwise read the
                                    denominator as wrong: a session carried across
                                    days is rated once, at its end.
                                -->
                                <p class="mt-0.5">
                                    {{ plural(training.experts, 'expert') }}, {{ plural(training.duration_days, 'day')
                                    }}<template v-if="training.evaluation_days !== training.duration_days">
                                        ({{ training.evaluation_days }} evaluated)</template>
                                </p>
                            </div>
                        </div>

                        <div class="text-xs text-csc-ink-subtle">
                            <AppBadge v-if="training.submissions === 0" status="pending" label="No replies yet" />
                            <template v-else>
                                <p class="flex items-baseline justify-between gap-3">
                                    <span class="text-base font-semibold text-csc-ink tabular-nums">
                                        {{ training.response_rate === null ? '—' : `${training.response_rate}%` }}
                                    </span>
                                    <span class="tabular-nums">{{ training.submissions }} of {{ plural(training.possible, 'form') }}</span>
                                </p>
                                <!-- Restates the figure above it, so it is drawn for the eye only. -->
                                <div class="mt-1.5 h-1.5 overflow-hidden rounded-full bg-csc-line" aria-hidden="true">
                                    <div
                                        class="h-full rounded-full bg-csc-blue"
                                        :style="{ width: `${Math.min(training.response_rate ?? 0, 100)}%` }"
                                    />
                                </div>
                            </template>
                        </div>

                        <AppButton
                            :href="training.url"
                            size="sm"
                            variant="ghost"
                            icon="eye"
                            class="justify-self-start"
                            :aria-label="`View results for ${training.title}`"
                        >
                            View results
                        </AppButton>
                    </li>
                </ul>
            </template>
        </div>
    </AuthenticatedLayout>
</template>
