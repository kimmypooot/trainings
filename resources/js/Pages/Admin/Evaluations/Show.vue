<script setup>
/**
 * One run's evaluation results: an expert-by-expert summary, the same numbers
 * broken down by training day, and the written answers underneath.
 *
 * The comments are deliberately last and complete rather than sampled. Ratings
 * tell the office whether to invite somebody back; the comments are what tell
 * them what to change, and a page that quotes three of forty is a page that
 * gets quoted from selectively.
 */
import { computed, ref } from 'vue';
import { Head, Link } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppIcon from '@/Components/AppIcon.vue';
import { dateParts } from '@/dateRange';

const props = defineProps({
    training: { type: Object, required: true },
    assignments: { type: Array, required: true },
    results: { type: Object, required: true },
    comments: { type: Array, required: true },
    criteria: { type: Array, required: true },
    scale: { type: Array, required: true },
});

const format = (value) => (value === null || value === undefined ? '—' : value.toFixed(2));

const dayFilter = ref(null);

const dayChips = computed(() =>
    Array.from({ length: props.training.duration_days }, (_, i) => ({
        value: String(i + 1),
        label: `Day ${i + 1}`,
        count: props.comments.filter((comment) => comment.day === i + 1).length,
    })).filter((chip) => chip.count > 0)
);

const visibleComments = computed(() =>
    dayFilter.value === null
        ? props.comments
        : props.comments.filter((comment) => comment.day === Number(dayFilter.value))
);

/**
 * "Days 1–3" reads better than "Days 1, 2, 3", and an assignment covering the
 * whole run is the common case that deserves the short label.
 */
const spans = (list) =>
    list.reduce((out, day) => {
        const last = out[out.length - 1];

        if (last && last[1] === day - 1) last[1] = day;
        else out.push([day, day]);

        return out;
    }, []);

const dayList = (list) =>
    spans(list)
        .map(([from, to]) => (from === to ? `${from}` : `${from}–${to}`))
        .join(', ');

const assignedDays = (assignment) => {
    const days = assignment.days ?? [];

    if (!days.length) return 'No days';
    if (days.length === props.training.duration_days) return 'All days';

    return `Day${days.length === 1 ? '' : 's'} ${dayList(days)}`;
};

/**
 * Where this assignment's feedback lands. Only worth saying when it differs
 * from the days they were present — an expert on one day is rated on that day,
 * and labelling it would be noise.
 */
const ratedOn = (assignment) => {
    const on = assignment.evaluated_on ?? [];

    if (!on.length || on.length === (assignment.days ?? []).length) return null;

    return `rated on day ${dayList(on)}`;
};

/*
 * One row per expert, whether or not anyone has rated them. The panel and the
 * scores used to be two lists of the same people. Somebody rated and later
 * taken off the run has no assignment left, but their scores still count.
 */
const experts = computed(() => {
    const scores = new Map(props.results.experts.map((expert) => [expert.expert_id, expert]));
    const assigned = props.assignments.map((assignment) => ({
        id: assignment.id,
        name: assignment.display_name,
        url: assignment.url,
        topic: assignment.topic,
        note: [assignedDays(assignment), ratedOn(assignment)].filter(Boolean).join(', '),
        score: scores.get(assignment.id) ?? null,
    }));
    const known = new Set(props.assignments.map((assignment) => assignment.id));

    return [
        ...assigned,
        ...props.results.experts
            .filter((expert) => !known.has(expert.expert_id))
            .map((expert) => ({
                id: expert.expert_id,
                name: expert.name,
                url: null,
                note: 'No longer assigned to this run',
                score: expert,
            })),
    ];
});

// Weighted by replies, so a day with three does not count as much as one with thirty.
const criterionMean = (score, key) =>
    score.days.reduce((sum, day) => sum + day.criteria[key] * day.responses, 0) / score.responses;

const replies = (row) =>
    `${row.responses} repl${row.responses === 1 ? 'y' : 'ies'}`;

const answers = [
    ['Learned', 'learned'],
    ['Liked most', 'liked_most'],
    ['Needs improvement', 'needs_improvement'],
    ['Suggestions', 'suggestions'],
];
</script>

<template>
    <Head :title="`Evaluations — ${training.title}`" />

    <AuthenticatedLayout title="Evaluation Results" current="admin-evaluations">
        <div class="mx-auto max-w-7xl space-y-5">
            <Link
                href="/admin/evaluations"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue hover:text-csc-blue-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            >
                <AppIcon name="chevron-left" size="sm" />
                Evaluations
            </Link>

            <section
                aria-labelledby="run-heading"
                class="flex flex-col gap-5 rounded-xl border border-csc-line bg-white p-5 shadow-sm sm:p-6 lg:flex-row lg:items-center"
            >
                <div class="flex min-w-0 flex-1 gap-4">
                    <AppDateTile v-bind="dateParts(training.starts_at)" />
                    <div class="min-w-0">
                        <h2 id="run-heading" class="text-lg font-semibold text-csc-ink">{{ training.title }}</h2>
                        <p class="mt-0.5 text-sm text-csc-ink-muted">{{ training.venue }}</p>
                        <p class="mt-0.5 text-xs text-csc-ink-subtle">
                            {{ training.training_code }}, {{ training.starts_at }}, {{ training.status_label.toLowerCase() }}
                        </p>
                    </div>
                </div>
                <dl class="flex gap-6 text-sm">
                    <div>
                        <dt class="text-xs text-csc-ink-subtle">Forms received</dt>
                        <dd class="text-xl font-bold text-csc-blue tabular-nums">{{ results.submissions }}</dd>
                    </div>
                    <div>
                        <dt class="text-xs text-csc-ink-subtle">Participants</dt>
                        <dd class="text-xl font-bold text-csc-blue tabular-nums">{{ results.expected_responses }}</dd>
                    </div>
                </dl>
                <AppButton :href="training.roster_url" variant="ghost" size="sm" icon="users" class="self-start lg:self-center">
                    Roster
                </AppButton>
            </section>

            <AppCard
                title="Ratings"
                subtitle="Mean score per criterion, 1 (strongly disagree) to 5 (strongly agree)."
                :padded="experts.length > 0"
            >
                <AppEmptyState
                    v-if="!experts.length"
                    icon="analytics"
                    title="No experts on this run"
                    description="Assign subject matter experts on the training's edit form; participants rate them at the end of each training day."
                />

                <!--
                    The criteria keep the same columns in every row, so experts
                    can still be compared down the page as they could in a table,
                    and the row folds up on a phone instead of scrolling sideways.
                -->
                <ul v-else class="divide-y divide-csc-line">
                    <li
                        v-for="expert in experts"
                        :key="expert.id"
                        class="grid gap-4 py-5 first:pt-0 last:pb-0 lg:grid-cols-[minmax(0,17rem)_minmax(0,1fr)] lg:gap-8"
                    >
                        <div class="flex min-w-0 gap-4">
                            <p
                                v-if="expert.score"
                                class="w-14 shrink-0 self-start rounded-lg bg-csc-blue-tint py-2 text-center text-xl leading-none font-bold text-csc-blue tabular-nums"
                            >
                                {{ format(expert.score.average) }}
                                <span class="mt-1 block text-2xs font-medium text-csc-ink-muted">of 5</span>
                            </p>
                            <div class="min-w-0">
                                <h3 class="text-sm font-semibold">
                                    <Link
                                        v-if="expert.url"
                                        :href="expert.url"
                                        class="rounded text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    >
                                        {{ expert.name }}
                                    </Link>
                                    <span v-else class="text-csc-ink">{{ expert.name }}</span>
                                </h3>
                                <p v-if="expert.topic" class="mt-0.5 text-xs text-csc-ink-muted">{{ expert.topic }}</p>
                                <p class="mt-0.5 text-xs text-csc-ink-subtle">{{ expert.note }}</p>
                                <p v-if="expert.score" class="mt-0.5 text-xs text-csc-ink-subtle">{{ replies(expert.score) }}</p>
                            </div>
                        </div>

                        <p v-if="!expert.score" class="self-center text-sm text-csc-ink-subtle">
                            No replies yet. Participants are asked at the end of the day.
                        </p>
                        <div v-else class="min-w-0">
                            <dl class="grid grid-cols-2 gap-x-6 gap-y-4 sm:grid-flow-col sm:auto-cols-fr sm:grid-cols-none">
                                <div v-for="criterion in criteria" :key="criterion.key" class="min-w-0">
                                    <dt class="text-xs text-csc-ink-muted" :title="criterion.statement">{{ criterion.short }}</dt>
                                    <dd>
                                        <span class="text-base font-semibold text-csc-ink tabular-nums">
                                            {{ format(criterionMean(expert.score, criterion.key)) }}
                                        </span>
                                        <span class="mt-1 block h-1.5 overflow-hidden rounded-full bg-csc-line" aria-hidden="true">
                                            <span
                                                class="block h-full rounded-full bg-csc-blue"
                                                :style="{ width: `${(criterionMean(expert.score, criterion.key) / 5) * 100}%` }"
                                            />
                                        </span>
                                    </dd>
                                </div>
                            </dl>

                            <!-- By day only where there is more than one: a single day repeats the row above. -->
                            <ul v-if="expert.score.days.length > 1" class="mt-4 space-y-2 text-xs text-csc-ink-subtle">
                                <li v-for="day in expert.score.days" :key="day.day" class="rounded-lg bg-csc-blue-tint/40 px-3 py-2">
                                    <p class="font-medium text-csc-ink">
                                        Day {{ day.day }}: {{ format(day.average) }}
                                        <span class="font-normal text-csc-ink-subtle">
                                            from {{ replies(day) }}<template v-if="day.response_rate !== null"> ({{ day.response_rate }}%)</template>
                                        </span>
                                    </p>
                                    <p class="mt-0.5 flex flex-wrap gap-x-4 gap-y-0.5 tabular-nums">
                                        <span v-for="criterion in criteria" :key="criterion.key">
                                            {{ criterion.short }} {{ format(day.criteria[criterion.key]) }}
                                        </span>
                                    </p>
                                </li>
                            </ul>
                        </div>
                    </li>
                </ul>
            </AppCard>

            <AppCard title="What participants wrote" :padded="comments.length > 0">
                <template v-if="comments.length">
                    <AppFilterChips
                        v-if="dayChips.length > 1"
                        v-model="dayFilter"
                        :options="dayChips"
                        allow-all
                        all-label="All days"
                        :all-count="comments.length"
                        size="sm"
                        aria-label="Filter comments by training day"
                        class="mb-5"
                    />

                    <ul class="divide-y divide-csc-line">
                        <li
                            v-for="comment in visibleComments"
                            :key="comment.id"
                            class="grid gap-3 py-5 first:pt-0 last:pb-0 lg:grid-cols-[13rem_minmax(0,1fr)] lg:gap-8"
                        >
                            <div class="min-w-0 text-xs text-csc-ink-subtle">
                                <h3 class="text-sm font-semibold wrap-anywhere text-csc-ink">{{ comment.participant }}</h3>
                                <p class="mt-0.5">Day {{ comment.day }}, sent {{ comment.submitted_at }}</p>
                            </div>

                            <div class="min-w-0 wrap-anywhere">
                                <dl class="grid gap-x-8 gap-y-3 text-sm sm:grid-cols-2">
                                    <template v-for="[label, key] in answers" :key="key">
                                        <div v-if="comment[key]">
                                            <dt class="text-xs text-csc-ink-subtle">{{ label }}</dt>
                                            <dd class="mt-0.5 leading-relaxed whitespace-pre-line text-csc-ink">{{ comment[key] }}</dd>
                                        </div>
                                    </template>
                                </dl>

                                <ul class="mt-3 space-y-1 border-l-2 border-csc-blue/20 pl-3 text-xs text-csc-ink-muted">
                                    <li v-for="(expert, index) in comment.experts" :key="index">
                                        Rated <span class="font-semibold text-csc-ink">{{ expert.name }}</span>
                                        {{ expert.average.toFixed(2) }}<template v-if="expert.comments">: “{{ expert.comments }}”</template>
                                    </li>
                                </ul>
                            </div>
                        </li>
                    </ul>
                </template>

                <AppEmptyState
                    v-else
                    icon="document"
                    title="No written feedback yet"
                    description="The narrative questions are optional, so ratings can arrive without them."
                />
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
