<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppButton from '@/Components/AppButton.vue';
import AppFileField from '@/Components/AppFileField.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppHelpLink from '@/Components/AppHelpLink.vue';
import AppModal from '@/Components/AppModal.vue';
import AppRowActions from '@/Components/AppRowActions.vue';
import AppPromptModal from '@/Components/AppPromptModal.vue';
import AppTextarea from '@/Components/AppTextarea.vue';
import TrainingDetailSections from '@/Components/TrainingDetailSections.vue';
import { dateParts, formatDateRange } from '@/dateRange';

const props = defineProps({
    registrations: { type: Array, required: true },
    /** The status filter in force, or null for everything. */
    filters: { type: Object, default: () => ({ status: null }) },
    /** Only the statuses this participant actually has. */
    statusOptions: { type: Array, default: () => [] },
});

/*
 * The status filter, driven by the URL.
 *
 * The dashboard's counts link straight in here with ?status=, so the filter has
 * to survive a cold load rather than living in component state — and a filtered
 * view is worth bookmarking and sharing with the office anyway.
 *
 * `replace` keeps the back button meaningful: flicking between chips should not
 * bury the page the participant arrived from under a dozen history entries.
 */
const filterTo = (status) =>
    router.get(
        '/my/registrations',
        status ? { status } : {},
        { preserveScroll: true, preserveState: true, replace: true }
    );

/*
 * Reading a training without leaving the list.
 *
 * "View training details" used to be a link to the detail page — a whole
 * navigation, and a page built around deciding whether to register, offered to
 * somebody who already has. The dialog answers the question that was actually
 * being asked ("what am I signed up for again?") and leaves the participant
 * where they were.
 *
 * No fetch behind it, unlike the catalogue's version: everything the dialog
 * shows is already in the props for this page. See RegistrationController.
 *
 * Holds the registration rather than its training, so the dialog can offer the
 * one action that belongs to a training you are already on.
 */
const detailing = ref(null);

/*
 * A run that has started is "past" to the server, which on its first morning
 * put the training somebody was sitting in below everything still to come —
 * without its venue or its join link. It gets its own group, first.
 *
 * The server sends newest first. That is right for a history and backwards for
 * what is coming, where the next one is the one being looked for.
 */
const groups = computed(() => {
    const underWay = props.registrations.filter((r) => r.training.is_under_way);
    const upcoming = props.registrations.filter((r) => !r.training.is_past).reverse();
    const past = props.registrations.filter((r) => r.training.is_past && !r.training.is_under_way);

    return [
        { label: 'Happening now', registrations: underWay, past: false },
        { label: 'Upcoming', registrations: upcoming, past: false },
        { label: 'Past', registrations: past, past: true },
    ].filter((group) => group.registrations.length);
});

/** Behind the All chip: the options are counted before the filter is applied. */
const total = computed(() => props.statusOptions.reduce((sum, option) => sum + option.count, 0));

const money = (value) =>
    Number(value).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

/** "21 Jan 2027, 8:30 AM – 4:30 PM": a one-day run has no need to say its date twice. */
const schedule = (training) => {
    const [startDay] = training.starts_at.split(', ');
    const [endDay, endTime] = (training.ends_at ?? '').split(', ');

    return formatDateRange(training.starts_at, startDay === endDay ? endTime : training.ends_at);
};

const tile = (date) => {
    const { day, month } = dateParts(date);

    return { day, month };
};

// Only while the place is live: a withdrawn or refused registration owes nothing.
const feeOutstanding = (registration) =>
    !registration.fee_settled && ['pending', 'approved'].includes(registration.status);

/*
 * Why the join link is not in the dialog yet.
 *
 * The link never reaches the client until it is earned (see
 * RegistrationController), so this only ever names the missing step — it never
 * has a link to withhold. Mirrors Trainings/Show, which is where this used to
 * be the only place a participant could find it.
 */
const joinLockedReason = (registration) => {
    const training = registration.training;

    if (!training.has_meeting_link || training.meeting_link) return null;

    if (!registration.fee_settled) {
        return 'The join link is released once your payment or promissory note is accepted.';
    }

    if (registration.status === 'pending') {
        return 'The join link is released once CSC approves your registration.';
    }

    return null;
};

/**
 * Withdrawing is a request, not an immediate cancellation — CSC caters and
 * prints against a confirmed head count — so the slot is held until reviewed.
 */
const withdrawing = ref(null);
const withdrawBusy = ref(false);

const closeWithdraw = () => {
    withdrawing.value = null;
    withdrawBusy.value = false;
};

const submitWithdrawal = (reason) => {
    withdrawBusy.value = true;

    router.delete(`/my/registrations/${withdrawing.value.id}`, {
        data: { reason },
        preserveScroll: true,
        onSuccess: closeWithdraw,
        onFinish: () => (withdrawBusy.value = false),
    });
};

/*
 * Post-training outputs for a supervisory course. The registration is asked
 * for rather than assumed, because a participant can be on more than one
 * supervisory run at a time and the file has to land against the right one.
 */
const submittingOutput = ref(null);

const outputForm = useForm({
    title: '',
    description: '',
    file: null,
});

const startOutput = (registration) => {
    outputForm.reset();
    outputForm.clearErrors();
    submittingOutput.value = registration;
};

const submitOutput = () => {
    outputForm.post(`/my/registrations/${submittingOutput.value.id}/outputs`, {
        preserveScroll: true,
        onSuccess: () => {
            submittingOutput.value = null;
            outputForm.reset();
        },
    });
};

/*
 * What a participant can do with a registration, built once.
 *
 * The output button stays where it is, inside the output panel — it belongs to
 * the document beside it rather than to the registration, and its label changes
 * with what has already been filed.
 */
const actionsFor = (registration, isPast) => {
    const actions = [
        {
            label: 'View training details',
            icon: 'eye',
            onClick: () => (detailing.value = registration),
        },
    ];

    // On the day of an online session this is what the page is opened for.
    if (registration.training.meeting_link && !isPast) {
        actions.unshift({
            label: 'Join session',
            icon: 'link',
            tone: 'success',
            href: registration.training.meeting_link,
            external: true,
            newTab: true,
        });
    }

    if (registration.can_withdraw) {
        actions.push({
            label: 'Request withdrawal',
            icon: 'close',
            tone: 'danger',
            onClick: () => (withdrawing.value = registration),
        });
    } else if (registration.withdrawal_pending) {
        /*
         * Shown refused rather than removed. A participant who has asked to
         * withdraw comes back to this row to find out what happened, and an
         * absent button answers nothing — they cannot tell whether the request
         * landed or whether the option was never there. Disabled with the
         * reason attached says both.
         */
        actions.push({
            label: 'Withdrawal requested',
            icon: 'clock',
            disabled: true,
            reason: 'Your slot is held until CSC reviews it.',
        });
    }

    return actions;
};

/*
 * A rejected supervisory document can be replaced. The re-upload is its own
 * modal because it needs a file, and it is only offered while the workflow
 * still allows one — once verified, the document is settled.
 */
const resubmitting = ref(null);

const resubmitForm = useForm({
    supporting_document: null,
});

const startResubmit = (registration) => {
    resubmitForm.reset();
    resubmitForm.clearErrors();
    resubmitting.value = registration;
};

const submitResubmit = () => {
    resubmitForm.post(`/my/registrations/${resubmitting.value.id}/supporting-document`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            resubmitting.value = null;
            resubmitForm.reset();
        },
    });
};
</script>

<template>
    <Head title="My Registrations" />

    <AuthenticatedLayout title="My Registrations" current="registrations">
        <div class="mx-auto max-w-7xl space-y-5">
            <AppHelpLink anchor="registering">What your registration status means</AppHelpLink>

            <!--
                Filter chips, shown only once there is more than one status to
                choose between — a single chip is a label pretending to be a
                control. Rendered above the empty state too, so a filter that
                happens to match nothing can still be cleared.
            -->
            <AppFilterChips
                v-if="statusOptions.length > 1"
                :model-value="filters.status ?? null"
                :options="statusOptions"
                aria-label="Filter registrations by status"
                allow-all
                :all-count="total"
                @update:model-value="filterTo"
            />

            <!--
                Two different nothings: no registrations at all, and none
                matching the filter. Telling a participant to go browse the
                catalogue when they have six registrations and a narrow filter
                on would be plainly wrong.
            -->
            <AppCard v-if="!registrations.length && filters.status" :padded="false">
                <h2 class="sr-only">Your registrations</h2>
                <AppEmptyState
                    title="No registrations with that status"
                    description="Nothing here matches the filter you have applied."
                    icon="bookmark"
                >
                    <template #action>
                        <AppButton icon="close" @click="filterTo(null)">Show All</AppButton>
                    </template>
                </AppEmptyState>
            </AppCard>

            <AppCard v-else-if="!registrations.length" :padded="false">
                <h2 class="sr-only">Your registrations</h2>
                <AppEmptyState
                    title="You have not registered for any training yet"
                    description="Browse the catalogue and reserve a slot — your registrations will be listed here."
                    icon="bookmark"
                >
                    <template #action>
                        <AppButton href="/trainings" icon="calendar">Browse Trainings</AppButton>
                    </template>
                </AppEmptyState>
            </AppCard>

            <template v-else>
                <section v-for="group in groups" :key="group.label">
                    <h2 class="mb-2 text-sm font-semibold text-csc-ink-muted">{{ group.label }}</h2>
                    <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                        <li v-for="registration in group.registrations" :key="registration.id" class="flex gap-4 p-4 sm:p-5">
                            <AppDateTile v-bind="tile(registration.training.starts_at)" />

                            <div class="min-w-0 flex-1">
                                <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                                    <div class="min-w-0">
                                        <h3 class="leading-snug font-semibold text-csc-blue">
                                            <button
                                                type="button"
                                                class="rounded text-left hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                @click="detailing = registration"
                                            >
                                                {{ registration.training.title }}
                                            </button>
                                        </h3>
                                        <p class="mt-0.5 text-sm text-csc-ink-muted">{{ schedule(registration.training) }}</p>
                                    </div>
                                    <AppBadge :status="registration.status" />
                                </div>

                                <ul class="mt-3 flex flex-col gap-x-6 gap-y-1.5 text-sm text-csc-ink-muted sm:flex-row sm:flex-wrap">
                                    <li v-if="registration.training.venue" class="flex items-start gap-2">
                                        <AppIcon name="map-pin" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                        <span class="min-w-0">
                                            <span class="sr-only">Venue: </span>{{ registration.training.venue }}
                                            <!-- How to find the room matters until the training is over, not after. -->
                                            <span
                                                v-if="registration.training.venue_details && !group.past"
                                                class="block text-xs leading-relaxed whitespace-pre-line text-csc-ink-subtle"
                                            >{{ registration.training.venue_details }}</span>
                                        </span>
                                    </li>
                                    <li v-if="registration.training.mode_label" class="flex items-start gap-2">
                                        <AppIcon name="clock" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                        <span>
                                            {{ registration.training.mode_label }}<template v-if="registration.training.duration_days">, {{ registration.training.duration_days }} day{{ registration.training.duration_days === 1 ? '' : 's' }}</template>
                                        </span>
                                    </li>
                                    <li v-if="registration.training.payment_required" class="flex items-start gap-2">
                                        <AppIcon name="card" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                        <span><span class="sr-only">Training fee: </span>₱{{ money(registration.training.payment_amount) }}</span>
                                    </li>
                                </ul>

                                <!--
                                    An open fee is the usual reason a place or a join
                                    link is held up, and this list never said so.
                                -->
                                <p
                                    v-if="feeOutstanding(registration)"
                                    class="mt-3 flex items-start gap-2 rounded-lg bg-warning-soft px-3 py-2 text-sm text-warning"
                                >
                                    <AppIcon name="info" size="sm" class="mt-0.5 shrink-0" />
                                    <span>
                                        Your training fee has not been confirmed yet.
                                        <Link
                                            href="/my/payments"
                                            class="rounded font-semibold underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        >Go to Payments</Link>
                                    </span>
                                </p>

                                <!--
                                    For a supervisory course the supporting document
                                    is reviewed separately from the registration, so
                                    the participant needs to see which state their
                                    proof is in — and to swap a rejected one.
                                -->
                                <div
                                    v-if="registration.supervisory_document && !group.past"
                                    class="mt-4 rounded-lg border border-csc-line bg-csc-blue-tint/30 p-3"
                                >
                                    <div class="flex flex-wrap items-center justify-between gap-3">
                                        <div class="flex flex-wrap items-center gap-2">
                                            <p class="text-sm font-semibold text-csc-ink">Supporting document</p>
                                            <AppBadge
                                                :status="`document_${registration.supervisory_document.status}`"
                                                :label="registration.supervisory_document.status_label"
                                            />
                                        </div>
                                        <AppButton
                                            v-if="registration.supervisory_document.can_resubmit"
                                            size="sm"
                                            variant="ghost"
                                            icon="upload"
                                            @click="startResubmit(registration)"
                                        >
                                            Re-upload
                                        </AppButton>
                                    </div>
                                    <p
                                        v-if="registration.supervisory_document.remarks"
                                        class="mt-2 border-t border-csc-line pt-2 text-sm text-csc-ink-muted"
                                    >
                                        <span class="font-medium">CSC:</span>
                                        {{ registration.supervisory_document.remarks }}
                                    </p>
                                </div>

                                <!--
                                    A supervisory course is not finished when the
                                    sessions are — the participant owes a written
                                    output, and HRD reviews it before the course
                                    counts as complete.
                                -->
                                <div
                                    v-if="registration.output_submission"
                                    class="mt-4 rounded-lg border border-csc-line bg-csc-blue-tint/30 p-3"
                                >
                                    <p class="text-sm font-semibold text-csc-ink">Training Output</p>

                                    <ul v-if="registration.output_submission.submitted.length" class="mt-2 space-y-2">
                                        <li
                                            v-for="output in registration.output_submission.submitted"
                                            :key="output.id"
                                            class="rounded-md border border-csc-line bg-white p-3"
                                        >
                                            <div class="flex flex-wrap items-start justify-between gap-2">
                                                <div class="min-w-0">
                                                    <a
                                                        :href="output.download_url"
                                                        class="rounded text-sm font-medium break-words text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                    >
                                                        {{ output.title }}
                                                    </a>
                                                    <p class="mt-0.5 text-xs break-words text-csc-ink-subtle">
                                                        {{ output.filename }} · {{ output.size }} · {{ output.submitted_at }}
                                                    </p>
                                                </div>
                                                <AppBadge :status="output.status" :label="output.status_label" />
                                            </div>
                                            <p
                                                v-if="output.remarks"
                                                class="mt-2 border-t border-csc-line pt-2 text-sm text-csc-ink-muted"
                                            >
                                                <span class="font-medium">CSC:</span> {{ output.remarks }}
                                            </p>
                                        </li>
                                    </ul>

                                    <p v-else class="mt-1 text-sm text-csc-ink-muted">
                                        You have not submitted an output for this training yet.
                                    </p>

                                    <AppButton
                                        class="mt-3"
                                        size="sm"
                                        :variant="registration.output_submission.submitted.length ? 'ghost' : 'primary'"
                                        icon="upload"
                                        @click="startOutput(registration)"
                                    >
                                        {{ registration.output_submission.submitted.length ? 'Submit Another' : 'Submit Output' }}
                                    </AppButton>
                                </div>

                                <AppRowActions :actions="actionsFor(registration, group.past)" layout="card" class="mt-4" />
                            </div>
                        </li>
                    </ul>
                </section>
            </template>
        </div>

        <AppPromptModal
            :open="withdrawing !== null"
            title="Request withdrawal"
            :description="
                withdrawing
                    ? `“${withdrawing.training.title}” — your slot is held until CSC reviews this.`
                    : undefined
            "
            label="Why are you withdrawing?"
            hint="CSC caters and prints against a confirmed head count, so every withdrawal is reviewed."
            confirm-label="Send request"
            :min-length="10"
            :processing="withdrawBusy"
            @confirm="submitWithdrawal"
            @close="closeWithdraw"
        />

        <AppModal
            :open="submittingOutput !== null"
            title="Submit training output"
            :subtitle="
                submittingOutput
                    ? `${submittingOutput.training.title} — CSC reviews every output before the course counts as complete.`
                    : ''
            "
            @close="submittingOutput = null"
        >
            <form class="space-y-4" @submit.prevent="submitOutput">
                <AppInput
                    v-model="outputForm.title"
                    label="Title"
                    placeholder="e.g. Re-entry Action Plan"
                    maxlength="255"
                    :error="outputForm.errors.title"
                    required
                />

                <AppTextarea
                    v-model="outputForm.description"
                    label="Description"
                    :rows="3"
                    maxlength="2000"
                    hint="Optional. Anything the reviewer should know about this submission."
                    :error="outputForm.errors.description"
                />

                <AppFileField
                    id="output-file"
                    label="File"
                    hint="PDF, Word, Excel, PowerPoint or an image. Up to 10 MB."
                    accept=".pdf,.doc,.docx,.xls,.xlsx,.ppt,.pptx,.jpg,.jpeg,.png"
                    :error="outputForm.errors.file"
                    :progress="outputForm.progress"
                    required
                    @change="outputForm.file = $event"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="submittingOutput = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="outputForm.processing">Submit Output</AppButton>
                </div>
            </form>
        </AppModal>

        <AppModal
            :open="resubmitting !== null"
            title="Re-upload supporting document"
            :subtitle="
                resubmitting
                    ? `${resubmitting.training.title} — CSC requires a document showing you supervise staff before this registration can proceed.`
                    : ''
            "
            @close="resubmitting = null"
        >
            <form class="space-y-4" @submit.prevent="submitResubmit">
                <AppFileField
                    id="supporting-document"
                    label="Designation, memorandum or office order"
                    hint="PDF, Word or an image. Up to 5 MB."
                    accept=".pdf,.jpg,.jpeg,.png,.doc,.docx"
                    :error="resubmitForm.errors.supporting_document"
                    :progress="resubmitForm.progress"
                    required
                    @change="resubmitForm.supporting_document = $event"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="resubmitting = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="resubmitForm.processing">Re-upload</AppButton>
                </div>
            </form>
        </AppModal>

        <!--
            The training, read in place. No slots or registration window here,
            unlike the catalogue's dialog: those answer "should I sign up",
            which is already settled for everything on this page.
        -->
        <AppModal
            :open="detailing !== null"
            :title="detailing?.training.title"
            :subtitle="detailing ? `${detailing.training.mode_label} · ${schedule(detailing.training)}` : null"
            size="lg"
            @close="detailing = null"
        >
            <template v-if="detailing">
                <dl class="grid gap-x-6 gap-y-5 text-sm sm:grid-cols-2">
                    <div>
                        <dt class="text-csc-ink-subtle">Date</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ schedule(detailing.training) }}</dd>
                    </div>
                    <div>
                        <dt class="text-csc-ink-subtle">Venue</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ detailing.training.venue }}</dd>
                    </div>
                    <div v-if="detailing.training.mode_label">
                        <dt class="text-csc-ink-subtle">Mode</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ detailing.training.mode_label }}</dd>
                    </div>
                    <div v-if="detailing.training.payment_required">
                        <dt class="text-csc-ink-subtle">Fee</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">₱{{ money(detailing.training.payment_amount) }}</dd>
                    </div>
                    <div v-if="detailing.training.category">
                        <dt class="text-csc-ink-subtle">Curriculum</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ detailing.training.category }}</dd>
                    </div>
                    <div v-if="detailing.training.duration_days">
                        <dt class="text-csc-ink-subtle">Duration</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">
                            {{ detailing.training.duration_days }} day{{ detailing.training.duration_days === 1 ? '' : 's' }}
                        </dd>
                    </div>
                    <div v-if="detailing.training.training_code">
                        <dt class="text-csc-ink-subtle">Training code</dt>
                        <dd class="mt-0.5 font-medium text-csc-ink">{{ detailing.training.training_code }}</dd>
                    </div>
                    <div class="sm:col-span-2">
                        <dt class="text-csc-ink-subtle">Your registration</dt>
                        <dd class="mt-1"><AppBadge :status="detailing.status" /></dd>
                    </div>
                </dl>

                <!--
                    The join link, once it has been earned. This is what the
                    dialog was missing while "Open the full page" was the only
                    way to it — and on the day of an online session it is the
                    single thing a participant comes to this page for.
                -->
                <div v-if="detailing.training.meeting_link" class="mt-5 rounded-lg bg-info-soft p-4">
                    <h3 class="flex items-center gap-2 text-sm font-semibold text-info">
                        <AppIcon name="link" size="sm" />
                        Join link
                    </h3>
                    <a
                        :href="detailing.training.meeting_link"
                        target="_blank"
                        rel="noopener noreferrer"
                        class="mt-1.5 block text-sm font-medium break-all text-csc-blue underline underline-offset-2 transition-colors hover:text-csc-blue-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                    >
                        {{ detailing.training.meeting_link }}
                    </a>
                    <p class="mt-1.5 text-xs text-csc-ink-subtle">
                        Please keep this link to yourself — it is issued to you alone.
                    </p>
                </div>

                <p
                    v-else-if="joinLockedReason(detailing)"
                    class="mt-5 flex items-start gap-2 rounded-lg bg-csc-blue-tint p-4 text-sm text-csc-ink-muted"
                >
                    <AppIcon name="lock" size="sm" class="mt-0.5 shrink-0" />
                    {{ joinLockedReason(detailing) }}
                </p>

                <TrainingDetailSections :training="detailing.training" class="mt-6" />
            </template>

            <template v-if="detailing" #footer>
                <div class="flex justify-end">
                    <AppButton variant="ghost" @click="detailing = null">Close</AppButton>
                </div>
            </template>
        </AppModal>
    </AuthenticatedLayout>
</template>
