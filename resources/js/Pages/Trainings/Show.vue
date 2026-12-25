<script setup>
import { computed, ref } from 'vue';
import { Head, Link, router, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppPromptModal from '@/Components/AppPromptModal.vue';
import TrainingDetailSections from '@/Components/TrainingDetailSections.vue';
import TrainingRegistrationForm from '@/Components/TrainingRegistrationForm.vue';
import { formatDateRange } from '@/dateRange';

const props = defineProps({
    training: { type: Object, required: true },
    registration: { type: Object, default: null },
    eligibility: { type: Object, required: true },
    chargeOptions: { type: Array, required: true },
    /** False when an invite-only page was opened without the current link. */
    invited: { type: Boolean, default: true },
    invite: { type: String, default: null },
});

const page = usePage();
const error = computed(() => page.props.errors?.registration);

const working = ref(false);
const withdrawing = ref(false);

const isActive = computed(
    () => props.registration && ['pending', 'approved', 'completed'].includes(props.registration.status)
);

// Why the join link is not on the page yet. The link itself never reaches the
// client until it is earned, so this only ever names the missing step.
const joinLockedReason = computed(() => {
    if (!props.training.has_meeting_link || props.training.meeting_link) {
        return null;
    }

    if (!props.registration) {
        return 'Register for this training to receive the join link.';
    }

    if (!props.registration.fee_settled) {
        return 'The join link is released once your payment or promissory note is accepted.';
    }

    if (props.registration.status === 'pending') {
        return 'The join link is released once CSC approves your registration.';
    }

    return null;
});

const fee = computed(() =>
    props.training.payment_amount
        ? `PHP ${new Intl.NumberFormat('en-PH').format(Number(props.training.payment_amount))}`
        : props.training.fee_waived
          ? 'Free for CSC employees'
          : 'Free'
);

const hasDetails = computed(() => {
    const { venue_details, description, target_participants, prerequisites, subject_matter_experts, is_supervisory } =
        props.training;

    return Boolean(
        venue_details || description || target_participants || prerequisites || subject_matter_experts?.length || is_supervisory
    );
});

const facts = computed(() =>
    [
        { icon: 'map-pin', label: 'Venue', value: props.training.venue },
        { icon: 'link', label: 'Mode', value: props.training.mode_label },
        props.training.duration_days && {
            icon: 'clock',
            label: 'Duration',
            value: `${props.training.duration_days} day${props.training.duration_days === 1 ? '' : 's'}`,
        },
        props.training.category && { icon: 'tag', label: 'Curriculum', value: props.training.category },
    ].filter(Boolean)
);

const submitWithdrawal = (reason) => {
    working.value = true;
    router.delete(`/my/registrations/${props.registration.id}`, {
        data: { reason },
        preserveScroll: true,
        onFinish: () => {
            working.value = false;
            withdrawing.value = false;
        },
    });
};
</script>

<template>
    <Head :title="training.title" />

    <AuthenticatedLayout title="Training Details" current="trainings">
        <div class="mx-auto max-w-6xl space-y-5">
            <Link
                href="/trainings"
                class="inline-flex items-center gap-1.5 text-sm font-medium text-csc-blue transition-colors hover:text-csc-blue-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
            >
                <svg class="size-4" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" aria-hidden="true">
                    <path d="M15 6l-6 6 6 6" stroke-linecap="round" stroke-linejoin="round" />
                </svg>
                All Trainings
            </Link>

            <AppAlert v-if="error" tone="danger">{{ error }}</AppAlert>

            <!--
                What it is on the left, what to do about it on the right. The
                panel stays in view on a wide screen, and on a phone it comes
                straight after the summary rather than under the full text.
            -->
            <div class="grid items-start gap-5 lg:grid-cols-[minmax(0,1fr)_20rem]">
                <AppCard>
                    <div class="flex gap-4">
                        <AppDateTile :day="training.day" :month="training.month" />
                        <div class="min-w-0">
                            <h2 class="text-xl leading-snug font-semibold tracking-tight text-balance text-csc-blue sm:text-2xl">
                                {{ training.title }}
                            </h2>
                            <p class="mt-1 text-sm text-csc-ink-muted">
                                {{ formatDateRange(training.starts_at, training.ends_at) }}
                            </p>
                            <div v-if="isActive || training.is_supervisory" class="mt-2.5 flex flex-wrap gap-1.5">
                                <AppBadge v-if="isActive" :status="registration.status" />
                                <AppBadge v-if="training.is_supervisory" status="supervisory" />
                            </div>
                        </div>
                    </div>

                    <dl class="mt-6 grid gap-5 border-t border-csc-line pt-5 text-sm sm:grid-cols-2">
                        <div v-for="fact in facts" :key="fact.label" class="relative pl-8">
                            <dt class="text-xs text-csc-ink-subtle">
                                <AppIcon :name="fact.icon" class="absolute top-0.5 left-0 text-csc-blue/60" />
                                {{ fact.label }}
                            </dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ fact.value }}</dd>
                        </div>
                    </dl>

                    <!-- The join link, once it has been earned. -->
                    <div v-if="training.meeting_link" class="mt-5 rounded-lg bg-info-soft p-4">
                        <h3 class="flex items-center gap-2 text-sm font-semibold text-info">
                            <AppIcon name="link" size="sm" />
                            Join link
                        </h3>
                        <a
                            :href="training.meeting_link"
                            target="_blank"
                            rel="noopener noreferrer"
                            class="mt-1.5 block text-sm font-medium break-all text-csc-blue underline underline-offset-2 transition-colors hover:text-csc-blue-deep focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                        >
                            {{ training.meeting_link }}
                        </a>
                        <p class="mt-1.5 text-xs text-csc-ink-subtle">
                            Please keep this link to yourself — it is issued to you alone.
                        </p>
                    </div>

                    <p v-else-if="joinLockedReason" class="mt-5 flex items-start gap-2 rounded-lg bg-csc-blue-tint p-4 text-sm text-csc-ink-muted">
                        <AppIcon name="lock" size="sm" class="mt-0.5 shrink-0" />
                        {{ joinLockedReason }}
                    </p>
                </AppCard>

                <AppCard class="lg:sticky lg:top-20 lg:row-span-2">
                    <p class="text-2xl font-bold" :class="training.payment_amount ? 'text-csc-ink' : 'text-success'">{{ fee }}</p>
                    <p v-if="training.accepts_promissory" class="mt-0.5 text-xs text-csc-ink-subtle">
                        Promissory notes are accepted.
                    </p>
                    <dl class="my-4 space-y-3 border-y border-csc-line py-4 text-sm">
                        <div>
                            <dt class="text-xs text-csc-ink-subtle">Seats</dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">
                                <template v-if="training.capacity === null">No limit</template>
                                <template v-else>{{ training.slots_remaining }} of {{ training.capacity }} left</template>
                            </dd>
                        </div>
                        <div v-if="training.registration_closes_at">
                            <dt class="text-xs text-csc-ink-subtle">Registration closes</dt>
                            <dd class="mt-0.5 font-medium text-csc-ink">{{ training.registration_closes_at }}</dd>
                        </div>
                    </dl>

                    <!-- Registered: offer withdrawal -->
                    <div v-if="isActive && ['pending', 'approved'].includes(registration.status)">
                        <div class="space-y-3">
                            <p
                                class="text-sm"
                                :class="registration.status === 'pending' ? 'text-warning' : 'text-success'"
                            >
                                <!--
                                    A pending registration on a paid run is not
                                    waiting on a person, it is waiting on the
                                    fee — the slot is confirmed by
                                    PaymentService::confirmSlotOnSettlement.
                                    Naming CSC as the blocker sent participants
                                    off to wait for a decision that was never
                                    going to arrive on its own.
                                -->
                                <template v-if="registration.status === 'pending' && !registration.fee_settled">
                                    Submitted on {{ registration.registered_at }} — your slot is held until
                                    the fee is settled.
                                </template>
                                <template v-else-if="registration.status === 'pending'">
                                    Submitted on {{ registration.registered_at }} — awaiting approval by CSC.
                                </template>
                                <template v-else>
                                    Approved. You registered on {{ registration.registered_at }}.
                                </template>
                            </p>
                            <p v-if="registration.withdrawal_pending" class="text-sm text-csc-ink-muted">
                                Withdrawal requested. Your slot is held until CSC reviews it.
                            </p>
                            <AppButton
                                v-else-if="registration.can_withdraw"
                                variant="ghost"
                                size="sm"
                                @click="withdrawing = true"
                            >
                                Request withdrawal
                            </AppButton>
                        </div>
                    </div>

                    <p v-else-if="isActive" class="text-sm font-medium text-success">
                        You completed this training.
                    </p>

                    <p v-else-if="training.registration_closed" class="text-sm font-medium text-csc-ink-subtle">
                        Registration for this training has closed.
                    </p>

                    <p v-else-if="training.is_full" class="text-sm font-medium text-danger">
                        This training is full.
                    </p>

                    <p v-else-if="training.registration_not_yet_open" class="text-sm text-csc-ink-muted">
                        You can register here once registration opens on
                        <span class="font-semibold text-csc-ink">{{ training.registration_opens_at }}</span>.
                    </p>

                    <p v-else-if="!invited" class="text-sm text-csc-ink-muted">
                        This training is by invitation only. Open your invitation link to register again.
                    </p>

                    <!-- Handles its own barred / questions / confirm steps. -->
                    <TrainingRegistrationForm
                        v-else
                        :training="training"
                        :eligibility="eligibility"
                        :charge-options="chargeOptions"
                        :invite="invite"
                    />
                </AppCard>

                <!-- The same long-form sections the catalogue's dialog shows. -->
                <AppCard v-if="hasDetails" title="About this training">
                    <TrainingDetailSections :training="training" class="[&>:first-child]:border-t-0 [&>:first-child]:pt-0" />
                </AppCard>
            </div>
        </div>

        <AppPromptModal
            :open="withdrawing"
            title="Request withdrawal"
            :description="`“${training.title}” — your slot is held until CSC reviews this.`"
            label="Why are you withdrawing?"
            hint="CSC caters and prints against a confirmed head count, so every withdrawal is reviewed."
            confirm-label="Send request"
            :min-length="10"
            :processing="working"
            @confirm="submitWithdrawal"
            @close="withdrawing = false"
        />
    </AuthenticatedLayout>
</template>
