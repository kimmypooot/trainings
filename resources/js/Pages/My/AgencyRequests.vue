<script setup>
import { ref } from 'vue';
import { Head, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppTextarea from '@/Components/AppTextarea.vue';
import AppModal from '@/Components/AppModal.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppFileField from '@/Components/AppFileField.vue';
import AppFormSection from '@/Components/AppFormSection.vue';
import AppStageTrack from '@/Components/AppStageTrack.vue';
import { dateParts, formatDateRange } from '@/dateRange';

const props = defineProps({
    requests: { type: Array, required: true },
    defaultAgency: { type: String, default: null },
    completionKinds: { type: Array, default: () => [] },
});

const tile = (date) => {
    const { day, month } = dateParts(date);

    return { day, month };
};

// --- New request -----------------------------------------------------------

const composing = ref(false);

const form = useForm({
    agency_name: props.defaultAgency ?? '',
    training_title: '',
    proposed_start: '',
    proposed_end: '',
    proposed_venue: '',
    expected_participants: '',
    request_letter: null,
});

const submit = () =>
    form.post('/my/agency-requests', {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            composing.value = false;
            form.reset();
            form.agency_name = props.defaultAgency ?? '';
        },
    });

// --- Returning the signed confirmation --------------------------------------

const confirming = ref(null);

const confirmForm = useForm({
    confirmed_start: '',
    confirmed_end: '',
    confirmed_venue: '',
    signed_confirmation_form: null,
});

const startConfirming = (request) => {
    confirming.value = request;
    confirmForm.reset();
    confirmForm.clearErrors();
    // Pre-filled with what was proposed: most confirmations agree to the dates
    // as asked, and retyping them is where transcription slips come from.
    confirmForm.confirmed_venue = request.proposed_venue;
};

const submitConfirmation = () =>
    confirmForm.post(`/my/agency-requests/${confirming.value.id}/confirmation`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            confirming.value = null;
            confirmForm.reset();
        },
    });

// --- Post-training documents ------------------------------------------------

const completing = ref(null);

const completionForm = useForm({
    certificate_of_duties: null,
    attendance_sheet: null,
    attendance_list: null,
    proof_of_payment: null,
    payment_amount: '',
});

const startCompleting = (request) => {
    completing.value = request;
    completionForm.reset();
    completionForm.clearErrors();
};

const submitCompletion = () =>
    completionForm.post(`/my/agency-requests/${completing.value.id}/completion`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            completing.value = null;
            completionForm.reset();
        },
    });

// --- Withdrawing ------------------------------------------------------------

const cancelling = ref(null);

const cancelForm = useForm({ reason: '' });

const startCancelling = (request) => {
    cancelling.value = request;
    cancelForm.reset();
    cancelForm.clearErrors();
};

const submitCancel = () =>
    cancelForm.post(`/my/agency-requests/${cancelling.value.id}/cancel`, {
        preserveScroll: true,
        onSuccess: () => {
            cancelling.value = null;
            cancelForm.reset();
        },
    });
</script>

<template>
    <Head title="Agency Requests" />

    <AuthenticatedLayout title="Agency Requests" current="agency-requests">
        <div class="mx-auto max-w-7xl space-y-5">
            <div class="flex flex-wrap items-center justify-between gap-x-6 gap-y-3">
                <p class="text-sm leading-relaxed text-csc-ink-muted">
                    Ask CSC to conduct a training for your own staff. You will need a letter of request signed by
                    your head of office.
                </p>
                <AppButton v-if="!composing && requests.length" icon="plus" @click="composing = true">
                    New Request
                </AppButton>
            </div>

            <form v-if="composing" class="space-y-5" @submit.prevent="submit">
                <AppFormSection title="The training" description="Who is asking, and for what.">
                    <div class="grid gap-5">
                        <AppInput
                            v-model="form.agency_name"
                            label="Agency"
                            hint="Leave as-is unless you are filing on behalf of another office."
                            :error="form.errors.agency_name"
                        />
                        <AppInput
                            v-model="form.training_title"
                            label="Training being requested"
                            :error="form.errors.training_title"
                            required
                        />
                        <AppInput
                            v-model="form.expected_participants"
                            label="Expected number of participants"
                            type="number"
                            min="1"
                            :error="form.errors.expected_participants"
                        />
                    </div>
                </AppFormSection>

                <AppFormSection title="When and where" description="A proposal. The final dates are agreed with HRD.">
                    <div class="grid gap-5 sm:grid-cols-2">
                        <AppInput
                            v-model="form.proposed_start"
                            label="Proposed start"
                            type="date"
                            :error="form.errors.proposed_start"
                            required
                        />
                        <AppInput
                            v-model="form.proposed_end"
                            label="Proposed end"
                            type="date"
                            :error="form.errors.proposed_end"
                            required
                        />
                        <AppInput
                            v-model="form.proposed_venue"
                            label="Proposed venue"
                            :error="form.errors.proposed_venue"
                            class="sm:col-span-2"
                            required
                        />
                    </div>
                </AppFormSection>

                <AppFormSection title="Letter of request" description="Signed by your head of office.">
                    <AppFileField
                        id="request-letter"
                        label="Letter of request"
                        hint="PDF or Word, up to 10 MB."
                        accept=".pdf,.doc,.docx"
                        required
                        :error="form.errors.request_letter"
                        :progress="form.progress"
                        @change="form.request_letter = $event"
                    />
                </AppFormSection>

                <div
                    class="sticky bottom-[calc(var(--tabbar-height)+env(safe-area-inset-bottom))] z-(--z-tabbar) flex justify-end gap-3 rounded-xl border border-csc-line bg-white/95 px-4 py-3 shadow-lg backdrop-blur sm:px-6 md:bottom-3"
                >
                    <AppButton variant="ghost" @click="composing = false">Cancel</AppButton>
                    <AppButton type="submit" :loading="form.processing" icon="check">Submit Request</AppButton>
                </div>
            </form>

            <AppCard v-if="!requests.length && !composing" :padded="false">
                <h2 class="sr-only">Your requests</h2>
                <AppEmptyState
                    title="No requests yet"
                    description="Requests you file on behalf of your agency appear here, with what CSC needs from you next."
                    icon="document"
                >
                    <template #action>
                        <AppButton icon="plus" @click="composing = true">New Request</AppButton>
                    </template>
                </AppEmptyState>
            </AppCard>

            <section v-if="requests.length">
                <h2 class="mb-2 text-sm font-semibold text-csc-ink-muted">Your requests</h2>
                <ul class="divide-y divide-csc-line rounded-xl border border-csc-line bg-white shadow-sm">
                    <li v-for="request in requests" :key="request.id" class="flex gap-4 p-4 sm:p-5">
                        <AppDateTile v-bind="tile(request.confirmed_start ?? request.proposed_start)" class="max-sm:hidden" />

                        <div class="min-w-0 flex-1">
                            <div class="flex flex-wrap items-start justify-between gap-x-4 gap-y-2">
                                <div class="min-w-0">
                                    <h3 class="leading-snug font-semibold text-csc-blue">{{ request.training_title }}</h3>
                                    <p class="mt-0.5 text-sm text-csc-ink-muted">{{ request.agency_name }}</p>
                                    <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                        <span class="font-mono">{{ request.request_code }}</span> · Filed {{ request.submitted_at }}
                                    </p>
                                </div>
                                <AppBadge :status="request.status" :label="request.status_label" />
                            </div>

                            <ul class="mt-3 flex flex-col gap-x-6 gap-y-1.5 text-sm text-csc-ink-muted sm:flex-row sm:flex-wrap">
                                <li class="flex items-start gap-2">
                                    <AppIcon name="calendar" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                    <span>
                                        {{
                                            formatDateRange(
                                                request.confirmed_start ?? request.proposed_start,
                                                request.confirmed_end ?? request.proposed_end
                                            )
                                        }}
                                        <span class="text-csc-ink-subtle">({{ request.confirmed_start ? 'confirmed' : 'proposed' }})</span>
                                    </span>
                                </li>
                                <li class="flex items-start gap-2">
                                    <AppIcon name="map-pin" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                    <span><span class="sr-only">Venue: </span>{{ request.confirmed_venue ?? request.proposed_venue }}</span>
                                </li>
                                <li v-if="request.expected_participants" class="flex items-start gap-2">
                                    <AppIcon name="users" size="sm" class="mt-0.5 shrink-0 text-csc-blue/60" />
                                    About {{ request.expected_participants }} participants
                                </li>
                            </ul>

                            <p class="mt-3 text-sm text-csc-ink">{{ request.message }}</p>

                            <p
                                v-if="request.rejection_reason"
                                class="mt-3 rounded-lg bg-danger-soft px-3 py-2 text-sm text-danger"
                            >
                                <span class="font-semibold">Reason:</span> {{ request.rejection_reason }}
                            </p>
                            <p
                                v-else-if="request.cancellation_reason"
                                class="mt-3 rounded-lg bg-csc-mist px-3 py-2 text-sm text-csc-ink-muted"
                            >
                                <span class="font-semibold">Reason:</span> {{ request.cancellation_reason }}
                            </p>

                            <!-- What HRD has asked for. -->
                            <div v-if="request.requirements_text" class="mt-4 rounded-lg bg-info-soft px-4 py-3">
                                <h4 class="text-sm font-semibold text-info">Requirements from HRD</h4>
                                <p class="mt-1 text-sm leading-relaxed break-words whitespace-pre-line text-csc-ink-muted">
                                    {{ request.requirements_text }}
                                </p>
                            </div>

                            <!-- Progress through the correspondence. -->
                            <AppStageTrack
                                v-if="request.is_open"
                                :stages="request.stages"
                                :aria-label="`Progress of ${request.request_code}`"
                                class="mt-5"
                            />

                            <!-- Everything that has changed hands. -->
                            <details v-if="request.documents.length" class="mt-4">
                                <summary
                                    class="inline-flex cursor-pointer items-center gap-1.5 rounded py-1 text-sm font-medium text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                >
                                    <AppIcon name="document" size="sm" />
                                    Documents ({{ request.documents.length }})
                                </summary>
                                <ul class="mt-2 grid gap-x-6 gap-y-3 sm:grid-cols-2">
                                    <li v-for="document in request.documents" :key="document.id" class="min-w-0 text-sm wrap-anywhere">
                                        <a
                                            :href="document.url"
                                            class="rounded font-medium text-csc-blue underline underline-offset-2 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        >
                                            {{ document.kind_label }}
                                        </a>
                                        <p class="text-xs text-csc-ink-subtle">
                                            {{ document.filename }} ({{ document.size }}), {{ document.uploaded_at }}
                                        </p>
                                    </li>
                                </ul>
                            </details>

                            <div
                                v-if="request.can_confirm || request.can_submit_completion || request.can_cancel"
                                class="mt-4 flex flex-wrap gap-2"
                            >
                                <AppButton v-if="request.can_confirm" size="sm" icon="upload" @click="startConfirming(request)">
                                    Return Signed Confirmation
                                </AppButton>
                                <AppButton
                                    v-if="request.can_submit_completion"
                                    size="sm"
                                    icon="upload"
                                    @click="startCompleting(request)"
                                >
                                    {{ request.completion_submitted ? 'Resubmit Documents' : 'Submit Post-Training Documents' }}
                                </AppButton>
                                <AppButton
                                    v-if="request.can_cancel"
                                    size="sm"
                                    variant="ghost"
                                    icon="close"
                                    @click="startCancelling(request)"
                                >
                                    Withdraw
                                </AppButton>
                            </div>
                        </div>
                    </li>
                </ul>
            </section>
        </div>

        <!-- Signed confirmation -->
        <AppModal
            :open="confirming !== null"
            title="Return the signed confirmation"
            :subtitle="
                confirming
                    ? `Confirm the final dates and venue for “${confirming.training_title}”.`
                    : undefined
            "
            @close="confirming = null"
        >
            <form class="space-y-4" @submit.prevent="submitConfirmation">
                <AppAlert v-if="confirming" tone="info">
                    Proposed: {{ confirming.proposed_start }} – {{ confirming.proposed_end }} at
                    {{ confirming.proposed_venue }}.
                </AppAlert>

                <div class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="confirmForm.confirmed_start"
                        label="Confirmed start"
                        type="date"
                        :error="confirmForm.errors.confirmed_start"
                        required
                    />
                    <AppInput
                        v-model="confirmForm.confirmed_end"
                        label="Confirmed end"
                        type="date"
                        :error="confirmForm.errors.confirmed_end"
                        required
                    />
                </div>

                <AppInput
                    v-model="confirmForm.confirmed_venue"
                    label="Confirmed venue"
                    :error="confirmForm.errors.confirmed_venue"
                    required
                />

                <AppFileField
                    id="signed-confirmation"
                    label="Signed confirmation form"
                    hint="The form HRD sent, signed by your head of office."
                    accept=".pdf,.jpg,.jpeg,.png"
                    required
                    :error="confirmForm.errors.signed_confirmation_form"
                    :progress="confirmForm.progress"
                    @change="confirmForm.signed_confirmation_form = $event"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="confirming = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="confirmForm.processing">
                        Submit Confirmation
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <!-- Post-training documents -->
        <AppModal
            :open="completing !== null"
            title="Post-training documents"
            subtitle="CSC verifies the payment against these before the request is closed."
            @close="completing = null"
        >
            <form class="space-y-4" @submit.prevent="submitCompletion">
                <AppAlert v-if="completionForm.errors.documents" tone="warning">
                    {{ completionForm.errors.documents }}
                </AppAlert>

                <AppFileField
                    v-for="kind in completionKinds"
                    :id="`completion-${kind.value}`"
                    :key="kind.value"
                    :label="kind.label"
                    :required="kind.required"
                    :hint="kind.required ? undefined : 'Optional.'"
                    accept=".pdf,.jpg,.jpeg,.png,.xls,.xlsx"
                    :error="completionForm.errors[kind.value]"
                    :progress="completionForm.progress"
                    @change="completionForm[kind.value] = $event"
                />

                <AppInput
                    v-model="completionForm.payment_amount"
                    label="Amount paid"
                    type="number"
                    step="0.01"
                    min="0"
                    :error="completionForm.errors.payment_amount"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="completing = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="completionForm.processing">
                        Submit Documents
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <!-- Withdraw -->
        <AppModal
            :open="cancelling !== null"
            title="Withdraw this request"
            subtitle="CSC HRD is told the reason."
            @close="cancelling = null"
        >
            <form class="space-y-4" @submit.prevent="submitCancel">
                <AppTextarea
                    v-model="cancelForm.reason"
                    label="Why are you withdrawing?"
                    :error="cancelForm.errors.reason"
                    required
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="cancelling = null">Keep It</AppButton>
                    <AppButton type="submit" variant="accent" :loading="cancelForm.processing">
                        Withdraw Request
                    </AppButton>
                </div>
            </form>
        </AppModal>
    </AuthenticatedLayout>
</template>
