<script setup>
/**
 * What the participant still owes an evaluation on, and what they have already
 * filed — one row per training day.
 *
 * Days that are closed are shown with the reason rather than hidden, because
 * "why can't I evaluate day 2 yet" is otherwise a phone call to the office.
 */
import { computed } from 'vue';
import { Head } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import { dateParts } from '@/dateRange';

const props = defineProps({
    trainings: { type: Array, required: true },
    pending: { type: Number, default: 0 },
});

/*
 * Trainings that still want an answer come first. The server lists them newest
 * first, which puts a form missed last month under ones already filed.
 */
const waiting = (training) => training.days.some((day) => day.open && !day.submitted);

const ordered = computed(() => [
    ...props.trainings.filter(waiting),
    ...props.trainings.filter((training) => !waiting(training)),
]);

/** "Thu, 10 Dec 2026" as the props of an AppDateTile. */
const tile = (date) => {
    const { day, month } = dateParts(date.split(', ')[1]);

    return { day, month };
};

/*
 * What is owed and what is done, in a shape the eye can find without reading a
 * paragraph.
 *
 * Counted here rather than asked of the server: every day of every training is
 * already in `trainings`, so a prop for this would be a second source for a
 * number the page can see, and the two would eventually disagree.
 *
 * "Submitted" is not the complement of "still to evaluate" — a day that has not
 * opened yet, and one whose sessions all carry over into a later day, are
 * neither — so both are counted rather than one being derived from the other.
 */
const days = computed(() => props.trainings.flatMap((training) => training.days));

const submitted = computed(() => days.value.filter((day) => day.submitted).length);
</script>

<template>
    <Head title="Session Evaluations" />

    <AuthenticatedLayout title="Session Evaluations" current="evaluations">
        <div class="mx-auto max-w-7xl space-y-5">
            <p class="text-sm leading-relaxed text-csc-ink-muted">
                At the end of each training day you are asked to rate the subject matter experts who
                delivered it. The form stays open after the day ends, so you can still answer one you
                missed.
            </p>

            <!--
                Capped, because a tile row divides the frame by however many
                tiles it has. The dashboard runs four across the 7xl frame and
                Payments three, giving tiles of roughly 300-390px; two tiles
                left unbounded in the same frame are ~590px each — the same
                component, twice the size, one screen apart. The cap keeps a
                summary figure looking like the summary figures everywhere else
                rather than like a pair of banners.
            -->
            <div v-if="days.length" class="grid grid-cols-2 gap-3 sm:max-w-3xl">
                <AppStatTile
                    label="Still to Evaluate"
                    :value="pending"
                    icon="clipboard"
                    :tone="pending > 0 ? 'warning' : 'brand'"
                    :caption="pending > 0 ? 'Open now' : 'Nothing waiting on you'"
                />
                <AppStatTile
                    label="Submitted"
                    :value="submitted"
                    icon="check-circle"
                    :tone="submitted > 0 ? 'success' : 'brand'"
                    caption="Forms you have filed"
                />
            </div>

            <AppCard v-if="!trainings.length" :padded="false">
                <h2 class="sr-only">Your sessions</h2>
                <AppEmptyState
                    icon="clipboard"
                    title="No sessions to evaluate"
                    description="Once a training day you are registered for has taken place, its evaluation form appears here."
                >
                    <template #action>
                        <AppButton href="/my/registrations" variant="ghost">My Registrations</AppButton>
                    </template>
                </AppEmptyState>
            </AppCard>

            <AppCard
                v-for="training in ordered"
                :key="training.registration_id"
                :title="training.title"
                :subtitle="`${training.training_code} · ${training.venue}`"
            >
                <ul class="divide-y divide-csc-line">
                    <li v-for="day in training.days" :key="day.day" class="flex gap-4 py-4 first:pt-0 last:pb-0">
                        <AppDateTile v-bind="tile(day.date)" />

                        <div class="flex min-w-0 flex-1 flex-col gap-3 sm:flex-row sm:items-center sm:justify-between sm:gap-6">
                            <div class="min-w-0">
                                <h3 class="text-sm font-semibold text-csc-ink">
                                    Day {{ day.day }}
                                    <span class="font-normal text-csc-ink-muted">· {{ day.date }}</span>
                                </h3>
                                <ul
                                    v-if="day.experts.length || day.continuing.length"
                                    class="mt-1 space-y-1 text-sm leading-snug text-csc-ink-muted"
                                >
                                    <li v-for="expert in day.experts" :key="expert">{{ expert }}</li>
                                    <!-- Listed beside the others they read as people this day's form asks about. -->
                                    <li v-for="expert in day.continuing" :key="expert">
                                        {{ expert }}
                                        <span class="block text-xs text-csc-ink-subtle">Session continues, so rated on a later day</span>
                                    </li>
                                </ul>
                                <p v-if="!day.open && !day.submitted" class="mt-1 text-xs text-csc-ink-subtle">
                                    {{ day.reason }}
                                </p>
                                <p
                                    v-if="day.submitted"
                                    class="mt-1.5 flex items-center gap-1.5 text-xs font-medium text-success"
                                >
                                    <AppIcon name="check" size="sm" class="shrink-0" />
                                    Submitted {{ day.submitted_at }}
                                </p>
                            </div>

                            <div class="shrink-0">
                                <AppButton
                                    v-if="day.open && !day.submitted"
                                    :href="day.url"
                                    size="sm"
                                    icon="clipboard"
                                    :aria-label="`Evaluate day ${day.day} of ${training.title}`"
                                >
                                    Evaluate
                                </AppButton>
                                <!--
                                    Ghost rather than a bare text link, so an
                                    answered row still has something pressable
                                    in it on a phone.
                                -->
                                <AppButton
                                    v-else-if="day.submitted"
                                    :href="day.url"
                                    size="sm"
                                    variant="ghost"
                                    icon="pencil"
                                    :aria-label="`View or amend day ${day.day} of ${training.title}`"
                                >
                                    View or Amend
                                </AppButton>
                                <!--
                                    A day whose sessions all carry over never opens
                                    — it is not waiting, it is folded into a later
                                    day — so "Not yet open" would be a small lie the
                                    participant would keep coming back to check.
                                -->
                                <span v-else class="inline-flex items-center gap-1.5 text-sm text-csc-ink-subtle">
                                    <AppIcon name="clock" size="sm" />
                                    {{ !day.experts.length && day.continuing.length ? 'Continues' : 'Not yet open' }}
                                </span>
                            </div>
                        </div>
                    </li>
                </ul>
            </AppCard>
        </div>
    </AuthenticatedLayout>
</template>
