<script setup>
/**
 * The participant's end-of-day evaluation of the day's subject matter experts.
 *
 * One page per training day, however many experts that day had. The ratings are
 * radio groups rather than a select or a star widget for two reasons: the scale
 * is a labelled agreement scale, not a score out of five, and a keyboard or
 * screen-reader user has to be able to hear "Agree" rather than "4".
 */
import { computed, nextTick, ref } from 'vue';
import { Head, Link, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppButton from '@/Components/AppButton.vue';
import AppFormSection from '@/Components/AppFormSection.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppTextarea from '@/Components/AppTextarea.vue';

const props = defineProps({
    training: { type: Object, required: true },
    day: { type: Object, required: true },
    experts: { type: Array, required: true },
    scale: { type: Array, required: true },
    criteria: { type: Array, required: true },
    existing: { type: Object, default: null },
    submitUrl: { type: String, required: true },
});

const blankRatings = () =>
    Object.fromEntries(
        props.experts.map((expert) => [
            expert.id,
            {
                ...Object.fromEntries(
                    props.criteria.map((criterion) => [
                        criterion.key,
                        props.existing?.ratings?.[expert.id]?.[criterion.key] ?? null,
                    ])
                ),
                comments: props.existing?.ratings?.[expert.id]?.comments ?? '',
            },
        ])
    );

const form = useForm({
    learned: props.existing?.learned ?? '',
    liked_most: props.existing?.liked_most ?? '',
    needs_improvement: props.existing?.needs_improvement ?? '',
    suggestions: props.existing?.suggestions ?? '',
    ratings: blankRatings(),
});

// Client-side only, and only to point at what is missing before a round trip —
// the server refuses an incomplete submission regardless.
const showMissing = ref(false);

const isAnswered = (expert, criterion) => form.ratings[expert.id][criterion.key] !== null;

const answeredFor = (expert) => props.criteria.filter((criterion) => isAnswered(expert, criterion)).length;

const answered = computed(() => props.experts.reduce((sum, expert) => sum + answeredFor(expert), 0));

const total = computed(() => props.experts.length * props.criteria.length);

const isMissing = (expert, criterion) => showMissing.value && !isAnswered(expert, criterion);

const formElement = ref(null);

/*
 * Takes the participant to the first statement they skipped. The button is a
 * long way below the ratings, so naming the gap at the top of the page looked
 * like a button that did nothing.
 */
const submit = async () => {
    const missing = props.experts
        .flatMap((expert) => props.criteria.map((criterion) => ({ expert, criterion })))
        .find(({ expert, criterion }) => !isAnswered(expert, criterion));

    if (missing) {
        showMissing.value = true;
        await nextTick();

        const radio = formElement.value.querySelector(
            `[name="${ratingName(missing.expert.id, missing.criterion.key)}"]`
        );
        radio.closest('fieldset').scrollIntoView({ block: 'center' });
        radio.focus({ preventScroll: true });

        return;
    }

    showMissing.value = false;
    form.post(props.submitUrl, { preserveScroll: true });
};

const ratingName = (expertId, key) => `rating-${expertId}-${key}`;
</script>

<template>
    <Head :title="`Evaluate Day ${day.number}`" />

    <AuthenticatedLayout title="Session Evaluation" current="evaluations">
        <div class="mx-auto max-w-5xl space-y-5">
            <Link
                href="/my/evaluations"
                class="inline-flex items-center gap-1.5 rounded text-sm font-medium text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            >
                <AppIcon name="chevron-left" size="sm" />
                Session Evaluations
            </Link>

            <div>
                <p class="text-sm font-semibold text-csc-ink-muted">
                    Day {{ day.number }} of {{ day.total }} · {{ day.date }}
                </p>
                <h2 class="mt-1 text-xl leading-snug font-semibold text-balance text-csc-blue sm:text-2xl">
                    {{ training.title }}
                </h2>
                <p class="mt-1 text-sm text-csc-ink-muted">{{ training.training_code }} · {{ training.venue }}</p>
                <p class="mt-3 max-w-3xl text-sm leading-relaxed text-csc-ink-muted">
                    Your answers help the Commission decide which resource persons to invite back and
                    what to change in the next run. They are read by the training staff, not by the
                    expert during the session.
                </p>
            </div>

            <AppAlert v-if="existing" tone="info" title="You have already submitted this day">
                Filed {{ existing.submitted_at }}. Changing an answer below replaces what you sent.
            </AppAlert>

            <form ref="formElement" class="space-y-5" @submit.prevent="submit">
                <AppFormSection
                    v-for="expert in experts"
                    :key="expert.id"
                    :title="expert.display_name"
                    :description="expert.topic || expert.organization"
                >
                    <template #status>
                        <p
                            class="mt-3 flex items-center gap-1.5 text-sm font-medium"
                            :class="answeredFor(expert) === criteria.length ? 'text-success' : 'text-csc-ink-muted'"
                        >
                            <AppIcon
                                :name="answeredFor(expert) === criteria.length ? 'check-circle' : 'clipboard'"
                                size="sm"
                            />
                            {{ answeredFor(expert) }} of {{ criteria.length }} rated
                        </p>
                    </template>

                    <div class="space-y-6">
                        <!--
                            A session that ran across more than one day is rated
                            once, here, at its end. Saying so matters: without
                            it the participant answers for this afternoon only
                            and the earlier days go unjudged.
                        -->
                        <p
                            v-if="expert.days && expert.days.length > 1"
                            class="rounded-lg bg-csc-blue-tint px-3 py-2 text-sm text-csc-ink-muted"
                        >
                            This session ran over
                            {{ expert.days.length }} days (day
                            {{ expert.days[0] }}–{{ expert.days[expert.days.length - 1] }}).
                            Your answers below cover all of them.
                        </p>

                        <!-- No rule on the fieldset: a legend sits on its top border, so the line ran through the statement. -->
                        <fieldset v-for="criterion in criteria" :key="criterion.key">
                            <legend class="text-sm font-medium text-csc-ink">{{ criterion.statement }}</legend>
                            <p
                                v-if="isMissing(expert, criterion)"
                                class="mt-1.5 flex items-center gap-1.5 text-sm font-medium text-danger"
                            >
                                <AppIcon name="info" size="sm" class="shrink-0" />
                                Please choose an answer
                            </p>

                            <!--
                                A row of five on anything wider than a phone, a
                                stack below that. The label sits beside the
                                control rather than under a bare number, so the
                                meaning of "3" never has to be remembered from a
                                legend further up the page.
                            -->
                            <div class="mt-2.5 grid gap-2 sm:grid-cols-5">
                                <label
                                    v-for="option in scale"
                                    :key="option.value"
                                    class="flex cursor-pointer items-center gap-2.5 rounded-lg border px-3 py-2.5 text-sm transition-colors has-focus-visible:outline-2 has-focus-visible:outline-offset-2 has-focus-visible:outline-csc-blue sm:flex-col sm:gap-1.5 sm:px-1.5 sm:py-3 sm:text-center"
                                    :class="
                                        form.ratings[expert.id][criterion.key] === option.value
                                            ? 'border-csc-blue bg-csc-blue-tint font-medium text-csc-blue'
                                            : isMissing(expert, criterion)
                                              ? 'border-danger text-csc-ink-muted hover:bg-csc-blue-tint/50'
                                              : 'border-csc-line text-csc-ink-muted hover:bg-csc-blue-tint/50'
                                    "
                                >
                                    <input
                                        v-model="form.ratings[expert.id][criterion.key]"
                                        type="radio"
                                        :name="ratingName(expert.id, criterion.key)"
                                        :value="option.value"
                                        class="size-4 shrink-0 accent-csc-blue outline-none"
                                    />
                                    <span class="font-semibold">{{ option.value }}</span>
                                    <span class="sm:text-xs sm:leading-tight">{{ option.label }}</span>
                                </label>
                            </div>
                        </fieldset>

                        <AppTextarea
                            v-model="form.ratings[expert.id].comments"
                            :label="`Comments on the facilitation of ${expert.name}`"
                            :rows="3"
                            maxlength="2000"
                            placeholder="Optional."
                            :error="form.errors[`ratings.${expert.id}.comments`]"
                        />
                    </div>
                </AppFormSection>

                <AppFormSection title="About the session" description="Optional. Answer only what you have something to say about.">
                    <div class="grid gap-5">
                        <AppTextarea
                            v-model="form.learned"
                            label="What are the things you have learned in this session that are relevant to your line of work?"
                            :rows="3"
                            maxlength="2000"
                            :error="form.errors.learned"
                        />
                        <AppTextarea
                            v-model="form.liked_most"
                            label="What parts of the session did you like the most?"
                            :rows="3"
                            maxlength="2000"
                            :error="form.errors.liked_most"
                        />
                        <AppTextarea
                            v-model="form.needs_improvement"
                            label="What needs to be improved?"
                            :rows="3"
                            maxlength="2000"
                            :error="form.errors.needs_improvement"
                        />
                        <AppTextarea
                            v-model="form.suggestions"
                            label="Other suggestions or recommendations"
                            :rows="3"
                            maxlength="2000"
                            :error="form.errors.suggestions"
                        />
                    </div>
                </AppFormSection>

                <!-- Beside the button that was just pressed: at the top of the page it was off the screen. -->
                <AppAlert v-if="form.errors.ratings || form.errors.day" tone="danger">
                    {{ form.errors.ratings || form.errors.day }}
                </AppAlert>

                <div
                    class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex flex-wrap items-center justify-end gap-x-4 gap-y-2 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-lg backdrop-blur sm:px-6 md:bottom-3"
                >
                    <p
                        class="mr-auto text-sm font-medium"
                        :class="showMissing && answered < total ? 'text-danger' : 'text-csc-ink-muted'"
                        role="status"
                    >
                        {{ answered }} of {{ total }} rated
                    </p>
                    <!-- The link at the top of the page is the way out on a phone, where the bar has room for one button. -->
                    <AppButton href="/my/evaluations" variant="ghost" class="max-sm:hidden">Cancel</AppButton>
                    <AppButton type="submit" :loading="form.processing" icon="check">
                        {{ existing ? 'Update Evaluation' : 'Submit Evaluation' }}
                    </AppButton>
                </div>
            </form>
        </div>
    </AuthenticatedLayout>
</template>
