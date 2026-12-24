<script setup>
import { computed, ref } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppIcon from '@/Components/AppIcon.vue';
import RequestQueueItem from '@/Components/RequestQueueItem.vue';
import AppButton from '@/Components/AppButton.vue';
import AppFileField from '@/Components/AppFileField.vue';
import AppInput from '@/Components/AppInput.vue';
import AppTextarea from '@/Components/AppTextarea.vue';
import AppModal from '@/Components/AppModal.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppPagination from '@/Components/AppPagination.vue';
import { useFilters, filteringClass } from '@/useFilters';
import { dateParts, formatDateRange } from '@/dateRange';

const props = defineProps({
    requests: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    counts: { type: Object, default: () => ({}) },
});

/*
 * "Waiting on us" is the default view. HRD's standing complaint about v1 was
 * chasing requests that were never theirs to move — a queue that mixes the two
 * is a queue nobody trusts, so whose move it is comes first.
 */
const tabs = [
    { value: 'ours', label: 'Awaiting HRD' },
    { value: 'theirs', label: 'Awaiting Agency' },
    { value: 'open', label: 'All Open' },
    { value: 'all', label: 'Everything' },
];

// The chips carry their own counts; `counts` is keyed the same way, so the two
// are paired here rather than looked up inside the markup.
const chips = computed(() => tabs.map((tab) => ({ ...tab, count: props.counts[tab.value] ?? null })));

/*
 * `counts` is what the tabs are numbered with, across the whole queue — it is
 * the thing that tells HRD there is work behind the tab they are not on, so it
 * must not be narrowed to the tab they are.
 */
const activeFilter = ref(props.filters.filter ?? 'ours');

const { filtering, apply } = useFilters({
    url: '/admin/agency-requests',
    only: ['requests', 'filters'],
    preserveScroll: true,
    query: () => ({ filter: activeFilter.value ?? undefined }),
});

// A tab is a click, so it goes at once rather than through the debounce.
const setFilter = (filter) => {
    activeFilter.value = filter;
    apply({ immediate: true });
};

const startOf = (request) => request.confirmed_start ?? request.proposed_start;

const emptyText = {
    ours: { title: 'Nothing is waiting on HRD', description: 'New agency requests land here first.' },
    theirs: { title: 'No agency owes us a reply', description: 'Requests move here once their requirements are sent.' },
    open: { title: 'No open requests', description: 'Agency requests appear here as they are filed.' },
    all: { title: 'No requests yet', description: 'Agency requests appear here as they are filed.' },
};

// Assign and notify-ord carry no payload; the server decides everything.
const simplePost = (url) => router.post(url, {}, { preserveScroll: true });

// --- Sending the requirements ----------------------------------------------

const sending = ref(null);

const requirementsForm = useForm({
    requirements_text: '',
    response_letter: null,
    blank_confirmation_form: null,
});

const startSending = (request) => {
    sending.value = request;
    requirementsForm.reset();
    requirementsForm.clearErrors();
};

const submitRequirements = () =>
    requirementsForm.post(`/admin/agency-requests/${sending.value.id}/requirements`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            sending.value = null;
            requirementsForm.reset();
        },
    });

// --- Verifying the payment --------------------------------------------------

const verifying = ref(null);

const verifyForm = useForm({ notes: '' });

const startVerifying = (request) => {
    verifying.value = request;
    verifyForm.reset();
    verifyForm.clearErrors();
};

const submitVerify = () =>
    verifyForm.post(`/admin/agency-requests/${verifying.value.id}/verify-payment`, {
        preserveScroll: true,
        onSuccess: () => {
            verifying.value = null;
            verifyForm.reset();
        },
    });

// --- Declining ---------------------------------------------------------------

const rejecting = ref(null);

const rejectForm = useForm({ reason: '', rejection_letter: null });

const startRejecting = (request) => {
    rejecting.value = request;
    rejectForm.reset();
    rejectForm.clearErrors();
};

const submitReject = () =>
    rejectForm.post(`/admin/agency-requests/${rejecting.value.id}/reject`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: () => {
            rejecting.value = null;
            rejectForm.reset();
        },
    });
</script>

<template>
    <Head title="Agency Requests" />

    <AuthenticatedLayout title="Agency Requests" current="admin-agency-requests">
        <div class="mx-auto max-w-7xl space-y-5">
            <AppFilterChips
                :model-value="filters.filter ?? 'ours'"
                :options="chips"
                aria-label="Filter agency requests by whose move it is"
                @update:model-value="setFilter"
            />

            <!--
                 The results dim while a filtered visit is out. The controls above stay
                 live — narrowing further mid-request is the normal thing to do — but
                 these rows are already superseded, so they stop taking clicks until
                 they have been redrawn.
            -->
            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <AppCard v-if="!requests.data.length" title="Agency Requests" :padded="false">
                    <AppEmptyState v-bind="emptyText[filters.filter] ?? emptyText.all" icon="document" />
                </AppCard>

                <template v-else>
                    <h2 class="sr-only">Requests</h2>
                    <ul class="space-y-4">
                        <RequestQueueItem
                            v-for="request in requests.data"
                            :key="request.id"
                            :title="request.training_title"
                            :subtitle="request.agency_name"
                            :status="request.status"
                            :status-label="request.status_label"
                            :stages="request.is_open || request.status === 'completed' ? request.stages : null"
                        >
                            <template #lead>
                                <AppDateTile v-bind="dateParts(startOf(request))" />
                            </template>
                            <template #meta>
                                <span class="font-mono">{{ request.request_code }}</span>, filed {{ request.submitted_at }}
                            </template>

                            <dl class="mt-4 grid grid-cols-2 gap-x-6 gap-y-3 text-sm">
                                <div>
                                    <dt class="text-xs text-csc-ink-subtle">
                                        {{ request.confirmed_start ? 'Confirmed dates' : 'Proposed dates' }}
                                    </dt>
                                    <dd class="mt-0.5 text-csc-ink">
                                        {{
                                            formatDateRange(
                                                startOf(request),
                                                request.confirmed_end ?? request.proposed_end,
                                            )
                                        }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-xs text-csc-ink-subtle">
                                        {{ request.confirmed_venue ? 'Confirmed venue' : 'Proposed venue' }}
                                    </dt>
                                    <dd class="mt-0.5 text-csc-ink">
                                        {{ request.confirmed_venue ?? request.proposed_venue }}
                                    </dd>
                                </div>
                                <div>
                                    <dt class="text-xs text-csc-ink-subtle">Requested by</dt>
                                    <dd class="mt-0.5 text-csc-ink wrap-anywhere">
                                        {{ request.requester }}
                                        <a
                                            v-if="request.requester_email"
                                            :href="`mailto:${request.requester_email}`"
                                            class="block rounded text-xs text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        >
                                            {{ request.requester_email }}
                                        </a>
                                    </dd>
                                </div>
                                <div v-if="request.expected_participants">
                                    <dt class="text-xs text-csc-ink-subtle">Expected participants</dt>
                                    <dd class="mt-0.5 text-csc-ink">About {{ request.expected_participants }}</dd>
                                </div>
                            </dl>

                            <p v-if="request.rejection_reason" class="mt-4 rounded-lg bg-danger-soft px-3 py-2.5 text-sm text-danger">
                                Declined: {{ request.rejection_reason }}
                            </p>
                            <p v-else-if="request.cancellation_reason" class="mt-4 rounded-lg bg-csc-mist px-3 py-2.5 text-sm text-csc-ink-muted">
                                Withdrawn by the agency: {{ request.cancellation_reason }}
                            </p>
                            <template #after>
                                <div v-if="request.requirements_text" class="mt-5 border-l-2 border-csc-line pl-3 text-sm">
                                    <p class="text-xs text-csc-ink-subtle">Requirements we sent</p>
                                    <p class="mt-0.5 leading-relaxed whitespace-pre-line text-csc-ink-muted">
                                        {{ request.requirements_text }}
                                    </p>
                                </div>

                                <div v-if="request.documents.length" class="mt-5">
                                    <p class="text-xs text-csc-ink-subtle">Documents</p>
                                    <ul class="mt-2 grid gap-x-6 gap-y-3 sm:grid-cols-2">
                                        <li v-for="document in request.documents" :key="document.id" class="flex gap-2 text-sm">
                                            <AppIcon name="document" size="sm" class="mt-0.5 shrink-0 text-csc-ink-subtle" />
                                            <div class="min-w-0 wrap-anywhere">
                                                <a
                                                    :href="document.url"
                                                    class="rounded font-medium text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                >
                                                    {{ document.kind_label }}
                                                </a>
                                                <p class="text-xs text-csc-ink-subtle">{{ document.filename }} ({{ document.size }})</p>
                                                <p class="text-xs text-csc-ink-subtle">
                                                    {{ document.uploaded_by ?? 'Unknown' }}, {{ document.uploaded_at }}
                                                </p>
                                            </div>
                                        </li>
                                    </ul>
                                </div>
                            </template>

                            <template #aside>
                                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-1">
                                    <div>
                                        <dt class="text-xs text-csc-ink-subtle">Handled by</dt>
                                        <dd class="mt-0.5 font-medium text-csc-ink">{{ request.assigned_to ?? 'No one yet' }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-csc-ink-subtle">ORD</dt>
                                        <dd class="mt-0.5 font-medium text-csc-ink">
                                            {{ request.ord_notified ? 'Notified' : 'Not notified' }}
                                        </dd>
                                    </div>
                                    <div v-if="request.completion_submitted">
                                        <dt class="text-xs text-csc-ink-subtle">Payment declared</dt>
                                        <dd class="mt-0.5 font-medium text-csc-ink">
                                            {{ request.payment_amount ? `₱${request.payment_amount}` : 'No amount given' }}
                                            <span v-if="request.payment_verified_at" class="block text-xs font-normal text-csc-ink-subtle">
                                                Verified {{ request.payment_verified_at }}
                                            </span>
                                        </dd>
                                    </div>
                                </dl>

                                <!--
                                    Only from confirmation on. The documents are asked for after the
                                    training has run, so listing them against a request filed
                                    yesterday flagged every row for something nobody owes yet.
                                -->
                                <div
                                    v-if="request.missing_documents.length && (request.completion_submitted || request.status === 'confirmed')"
                                    class="text-xs"
                                >
                                    <p
                                        class="flex items-center gap-1.5 font-semibold"
                                        :class="request.completion_submitted ? 'text-warning' : 'text-csc-ink-muted'"
                                    >
                                        <AppIcon :name="request.completion_submitted ? 'warning' : 'clock'" size="sm" class="shrink-0" />
                                        {{ request.completion_submitted ? 'Missing documents' : 'Due after the training' }}
                                    </p>
                                    <ul class="mt-1 list-disc space-y-0.5 pl-5 text-csc-ink-muted">
                                        <li v-for="kind in request.missing_documents" :key="kind">{{ kind }}</li>
                                    </ul>
                                </div>
                            </template>

                            <!-- The step that moves the request leads; the rest follow it. -->
                            <template
                                v-if="request.can_send_requirements || request.can_verify_payment || request.can_assign || request.can_notify_ord || request.can_reject"
                                #actions
                            >
                                <AppButton v-if="request.can_verify_payment" size="sm" icon="check" @click="startVerifying(request)">
                                    Verify Payment &amp; Complete
                                </AppButton>
                                <AppButton v-if="request.can_send_requirements" size="sm" icon="upload" @click="startSending(request)">
                                    Send Requirements
                                </AppButton>
                                <AppButton
                                    v-if="request.can_assign"
                                    size="sm"
                                    variant="ghost"
                                    icon="user"
                                    @click="simplePost(`/admin/agency-requests/${request.id}/assign`)"
                                >
                                    Assign to Me
                                </AppButton>
                                <AppButton
                                    v-if="request.can_notify_ord"
                                    size="sm"
                                    variant="ghost"
                                    icon="envelope"
                                    @click="simplePost(`/admin/agency-requests/${request.id}/notify-ord`)"
                                >
                                    Mark ORD Notified
                                </AppButton>
                                <AppButton v-if="request.can_reject" size="sm" variant="ghost" icon="close" @click="startRejecting(request)">
                                    Decline
                                </AppButton>
                            </template>
                        </RequestQueueItem>
                    </ul>
                </template>

                <AppPagination :pagination="requests" label="requests" class="pt-1" />
            </div>
        </div>

        <!-- Requirements -->
        <AppModal
            :open="sending !== null"
            title="Send the requirements"
            :subtitle="
                sending ? `Reply to ${sending.agency_name} about “${sending.training_title}”.` : undefined
            "
            @close="sending = null"
        >
            <form class="space-y-4" @submit.prevent="submitRequirements">
                <AppTextarea
                    v-model="requirementsForm.requirements_text"
                    label="What the agency must provide"
                    :rows="5"
                    hint="Shown to the agency and included in the notification they receive."
                    :error="requirementsForm.errors.requirements_text"
                    required
                />

                <AppFileField
                    id="response-letter"
                    label="HRD response letter"
                    accept=".pdf,.doc,.docx"
                    required
                    :error="requirementsForm.errors.response_letter"
                    :progress="requirementsForm.progress"
                    @change="requirementsForm.response_letter = $event"
                />

                <AppFileField
                    id="blank-form"
                    label="Confirmation form to be signed"
                    hint="Optional — some requests need only the letter."
                    accept=".pdf,.doc,.docx"
                    :error="requirementsForm.errors.blank_confirmation_form"
                    :progress="requirementsForm.progress"
                    @change="requirementsForm.blank_confirmation_form = $event"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="sending = null">Cancel</AppButton>
                    <AppButton type="submit" :loading="requirementsForm.processing">
                        Send Requirements
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <!-- Verify payment -->
        <AppModal
            :open="verifying !== null"
            title="Verify payment and complete"
            :subtitle="
                verifying
                    ? `Closes ${verifying.request_code}. Check the proof of payment before confirming.`
                    : undefined
            "
            @close="verifying = null"
        >
            <form class="space-y-4" @submit.prevent="submitVerify">
                <AppInput
                    v-model="verifyForm.notes"
                    label="Notes"
                    hint="Optional. Recorded against the request."
                    :error="verifyForm.errors.notes"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="verifying = null">Cancel</AppButton>
                    <AppButton type="submit" icon="check" :loading="verifyForm.processing">
                        Verify and Complete
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <!-- Decline -->
        <AppModal
            :open="rejecting !== null"
            title="Decline this request"
            subtitle="The agency is shown the reason and sent a notification."
            @close="rejecting = null"
        >
            <form class="space-y-4" @submit.prevent="submitReject">
                <AppTextarea
                    v-model="rejectForm.reason"
                    label="Reason for declining"
                    :error="rejectForm.errors.reason"
                    required
                />

                <AppFileField
                    id="rejection-letter"
                    label="Rejection letter"
                    hint="Optional — attach the formal letter if one was issued."
                    accept=".pdf,.doc,.docx"
                    :error="rejectForm.errors.rejection_letter"
                    :progress="rejectForm.progress"
                    @change="rejectForm.rejection_letter = $event"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="rejecting = null">Cancel</AppButton>
                    <AppButton type="submit" variant="accent" :loading="rejectForm.processing">
                        Decline Request
                    </AppButton>
                </div>
            </form>
        </AppModal>
    </AuthenticatedLayout>
</template>
