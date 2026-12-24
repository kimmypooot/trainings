<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppButton from '@/Components/AppButton.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppTextarea from '@/Components/AppTextarea.vue';

import RequestQueueItem from '@/Components/RequestQueueItem.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppModal from '@/Components/AppModal.vue';
import AppPromptModal from '@/Components/AppPromptModal.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppPagination from '@/Components/AppPagination.vue';
import { useFilters, filteringClass } from '@/useFilters';

const props = defineProps({
    requests: { type: Object, required: true },
    counts: { type: Object, default: () => ({}) },
    filters: { type: Object, default: () => ({}) },
    statuses: { type: Array, default: () => [] },
    pipeline: { type: Array, default: () => [] },
    settings: { type: Object, required: true },
});

const money = (value) =>
    Number(value).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

const search = ref(props.filters.search ?? '');
// `||`, not `??`: with no filter the server sends an empty string and shows this
// stage, and the strip used to light nothing at all on arrival.
const statusFilter = ref(props.filters.status || 'payment_verification_pending');

// `counts` drives the stage chips and counts the whole queue, so it is not
// reloaded; `settings` and `pipeline` are reference data.
const { filtering, apply } = useFilters({
    url: '/admin/physical-or',
    only: ['requests', 'filters'],
    preserveScroll: true,
    query: () => ({
        search: search.value || undefined,
        status: statusFilter.value || undefined,
    }),
});

watch(search, () => apply());
watch(statusFilter, () => apply({ immediate: true }));

// The stage chips and their counts, paired once. `counts` covers the whole
// queue rather than the filtered page — that is the point of a chip, see
// AppFilterChips — so it is not reloaded with the rows.
const stageChips = computed(() =>
    props.statuses.map((status) => ({ ...status, count: props.counts[status.value] ?? 0 }))
);

const stagesOf = (request) => {
    const position = props.pipeline.findIndex((stage) => stage.value === request.status);

    return props.pipeline.map((stage, index) => ({ label: stage.label, reached: index <= position }));
};

// Advancing is a confirm, declining needs a reason — same split as the refund
// queue. Shipped is special: it carries the courier and tracking number, so it
// opens a small form instead of a bare confirmation.
const prompt = ref(null);
const promptBusy = ref(false);
const confirm = ref(null);
const confirmBusy = ref(false);
const shipping = ref(null);

const closePrompt = () => {
    prompt.value = null;
    promptBusy.value = false;
};
const closeConfirm = () => {
    confirm.value = null;
    confirmBusy.value = false;
};

const confirmPrompt = (reason) => {
    promptBusy.value = true;
    prompt.value.onConfirm(reason);
};
const confirmDecision = () => {
    confirmBusy.value = true;
    confirm.value.onConfirm();
};

const post = (url, payload) =>
    router.post(url, payload, {
        preserveScroll: true,
        onSuccess: () => {
            closePrompt();
            closeConfirm();
            shipping.value = null;
            shipForm.reset();
        },
        onFinish: () => {
            promptBusy.value = false;
            confirmBusy.value = false;
        },
    });

const advanceRequest = (request) => {
    // Handing it to a courier is the one stage that needs data, so it is its
    // own modal; every other move is a yes/no.
    if (request.next_stage.value === 'shipped') {
        shipping.value = request;
        shipForm.reset();
        shipForm.clearErrors();
        return;
    }

    confirm.value = {
        title: `Move to ${request.next_stage.label}?`,
        description: `${request.request_code} moves to ${request.next_stage.label}. ${request.participant} is notified.`,
        confirmLabel: `Move to ${request.next_stage.label}`,
        onConfirm: () =>
            post(`/admin/physical-or/${request.id}/review`, {
                decision: 'advance',
                target: request.next_stage.value,
            }),
    };
};

const rejectRequest = (request) => {
    prompt.value = {
        title: 'Decline this request',
        description: `The participant is shown this reason for the declined ${request.request_code} request.`,
        label: 'Reason for declining',
        confirmLabel: 'Decline request',
        minLength: 10,
        onConfirm: (reason) =>
            post(`/admin/physical-or/${request.id}/review`, {
                decision: 'reject',
                rejection_reason: reason,
            }),
    };
};

const shipForm = useForm({
    decision: 'advance',
    target: 'shipped',
    courier_name: '',
    tracking_number: '',
    notes: '',
});

const submitShip = () =>
    shipForm.post(`/admin/physical-or/${shipping.value.id}/review`, {
        preserveScroll: true,
        onSuccess: () => {
            shipping.value = null;
            shipForm.reset();
        },
    });

// The GCash details participants are asked to pay. Editing them here edits the
// modal on every participant's Payments page.
const editingSettings = ref(false);
const settingsForm = useForm({
    gcash_number: props.settings.gcash_number,
    account_name: props.settings.account_name,
    courier_fee: props.settings.courier_fee,
    instructions: props.settings.instructions,
});

const openSettings = () => {
    settingsForm.reset();
    settingsForm.clearErrors();
    settingsForm.gcash_number = props.settings.gcash_number;
    settingsForm.account_name = props.settings.account_name;
    settingsForm.courier_fee = props.settings.courier_fee;
    settingsForm.instructions = props.settings.instructions;
    editingSettings.value = true;
};

const submitSettings = () =>
    settingsForm.post('/admin/physical-or/settings', {
        preserveScroll: true,
        onSuccess: () => {
            editingSettings.value = false;
            settingsForm.reset();
        },
    });
</script>

<template>
    <Head title="Physical OR Requests" />

    <AuthenticatedLayout title="Physical OR Requests" current="admin-physical-or">
        <div class="mx-auto max-w-7xl space-y-5">
            <div class="flex flex-col gap-3 sm:flex-row sm:items-center">
                <AppInput
                    v-model="search"
                    label=""
                    type="search"
                    placeholder="Name, OR number, tracking number or request code"
                    aria-label="Find physical OR requests"
                    class="min-w-0 sm:max-w-md sm:flex-1"
                />
                <AppButton variant="ghost" icon="settings" class="sm:ml-auto" @click="openSettings">
                    GCash &amp; delivery settings
                </AppButton>
            </div>

            <AppFilterChips
                v-model="statusFilter"
                :options="stageChips"
                aria-label="Filter physical OR requests by stage"
            />

            <!--
                 The results dim while a filtered visit is out. The controls above stay
                 live — narrowing further mid-request is the normal thing to do — but
                 these rows are already superseded, so they stop taking clicks until
                 they have been redrawn.
            -->
            <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                <AppCard v-if="!requests.data.length" title="Physical OR Requests" :padded="false">
                    <AppEmptyState
                        :title="search ? 'No match at this stage' : 'Nothing at this stage'"
                        :description="
                            search
                                ? 'The search looks inside the stage selected above. Try another stage.'
                                : 'Requests filed by participants appear here, awaiting their next move.'
                        "
                        icon="document"
                    />
                </AppCard>

                <template v-else>
                    <h2 class="sr-only">Requests</h2>
                    <ul class="space-y-4">
                        <RequestQueueItem
                            v-for="request in requests.data"
                            :key="request.id"
                            :title="request.participant"
                            :subtitle="request.training"
                            :status="request.status"
                            :status-label="request.status_label"
                            :stages="request.status === 'rejected' ? null : stagesOf(request)"
                        >
                            <template #meta>
                                <span class="font-mono">{{ request.request_code }}</span>, sent {{ request.submitted_at }}
                            </template>

                            <p v-if="request.notes" class="mt-4 text-sm leading-relaxed whitespace-pre-line text-csc-ink">
                                {{ request.notes }}
                            </p>

                            <p v-if="request.status === 'rejected'" class="mt-4 rounded-lg bg-danger-soft px-3 py-2.5 text-sm text-danger">
                                Declined<template v-if="request.rejection_reason">: {{ request.rejection_reason }}</template>
                            </p>

                            <template #after>
                                <details v-if="request.trail.length > 1" class="mt-4">
                                    <summary
                                        class="w-fit cursor-pointer rounded py-1 text-xs font-medium text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    >
                                        History ({{ request.trail.length }})
                                    </summary>
                                    <ol class="mt-2 space-y-1.5 border-l-2 border-csc-line pl-3">
                                        <li v-for="(entry, index) in request.trail" :key="index" class="text-xs">
                                            <span class="font-medium text-csc-ink">{{ entry.to }}</span>
                                            <span class="text-csc-ink-subtle"> · {{ entry.actor }} · {{ entry.at }}</span>
                                            <p v-if="entry.notes" class="text-csc-ink-muted">{{ entry.notes }}</p>
                                        </li>
                                    </ol>
                                </details>
                            </template>

                            <!-- What the officer checks the parcel against, then the next move. -->
                            <template #aside>
                                <dl class="grid grid-cols-2 gap-3 sm:grid-cols-3 lg:grid-cols-1">
                                    <div>
                                        <dt class="text-xs text-csc-ink-subtle">OR number</dt>
                                        <dd class="mt-0.5 font-mono font-medium text-csc-ink">{{ request.or_number || '—' }}</dd>
                                    </div>
                                    <div>
                                        <dt class="text-xs text-csc-ink-subtle">Courier fee</dt>
                                        <dd class="mt-0.5 font-medium text-csc-ink">₱{{ money(request.courier_fee) }}</dd>
                                    </div>
                                    <div v-if="request.verified_by">
                                        <dt class="text-xs text-csc-ink-subtle">Fee verified by</dt>
                                        <dd class="mt-0.5 text-csc-ink">{{ request.verified_by }}</dd>
                                    </div>
                                    <div v-if="request.courier_name">
                                        <dt class="text-xs text-csc-ink-subtle">Courier</dt>
                                        <dd class="mt-0.5 text-csc-ink">{{ request.courier_name }}</dd>
                                    </div>
                                    <div v-if="request.courier_name">
                                        <dt class="text-xs text-csc-ink-subtle">Tracking number</dt>
                                        <dd class="mt-0.5 font-mono text-csc-ink">{{ request.tracking_number || '—' }}</dd>
                                    </div>
                                </dl>
                                <a
                                    v-if="request.can_act && request.proof_url"
                                    :href="request.proof_url"
                                    target="_blank"
                                    rel="noopener noreferrer"
                                    class="inline-flex w-fit items-center gap-1.5 rounded font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                >
                                    <AppIcon name="eye" size="sm" />
                                    View fee proof
                                </a>
                            </template>
                            <template v-if="request.can_act" #actions>
                                <AppButton v-if="request.next_stage" size="sm" icon="check" @click="advanceRequest(request)">
                                    {{ request.next_stage.value === 'shipped' ? 'Ship' : `Move to ${request.next_stage.label}` }}
                                </AppButton>
                                <AppButton size="sm" variant="ghost" icon="close" @click="rejectRequest(request)">
                                    Decline
                                </AppButton>
                            </template>
                        </RequestQueueItem>
                    </ul>
                </template>

                <AppPagination :pagination="requests" label="physical OR requests" class="pt-1" />
            </div>
        </div>

        <AppPromptModal
            :open="prompt !== null"
            :title="prompt?.title ?? ''"
            :description="prompt?.description"
            :label="prompt?.label"
            :confirm-label="prompt?.confirmLabel"
            :min-length="prompt?.minLength ?? 1"
            :processing="promptBusy"
            @confirm="confirmPrompt"
            @close="closePrompt"
        />

        <AppConfirmModal
            :open="confirm !== null"
            :title="confirm?.title ?? ''"
            :description="confirm?.description"
            :confirm-label="confirm?.confirmLabel"
            :processing="confirmBusy"
            @confirm="confirmDecision"
            @close="closeConfirm"
        />

        <AppModal
            :open="shipping !== null"
            title="Ship this request"
            :subtitle="shipping ? `${shipping.request_code} — ${shipping.participant}. The tracking number goes straight to the participant.` : undefined"
            @close="shipping = null"
        >
            <form class="space-y-4" @submit.prevent="submitShip">
                <AppInput
                    v-model="shipForm.courier_name"
                    label="Courier name"
                    :error="shipForm.errors.courier_name"
                    required
                />
                <AppInput
                    v-model="shipForm.tracking_number"
                    label="Tracking number"
                    hint="The participant can check the parcel with this."
                    :error="shipForm.errors.tracking_number"
                    required
                />
                <AppTextarea
                    v-model="shipForm.notes"
                    label="Notes"
                    hint="Optional. Recorded against the request."
                    :error="shipForm.errors.notes"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="shipping = null">Cancel</AppButton>
                    <AppButton type="submit" icon="check" :loading="shipForm.processing">
                        Mark shipped
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <AppModal
            :open="editingSettings"
            title="GCash &amp; delivery settings"
            subtitle="What every participant sees in the physical OR request modal."
            @close="editingSettings = false"
        >
            <form class="space-y-4" @submit.prevent="submitSettings">
                <div class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="settingsForm.gcash_number"
                        label="GCash number"
                        :error="settingsForm.errors.gcash_number"
                        required
                    />
                    <AppInput
                        v-model="settingsForm.account_name"
                        label="Account name"
                        :error="settingsForm.errors.account_name"
                        required
                    />
                </div>
                <AppInput
                    v-model="settingsForm.courier_fee"
                    label="Courier fee (PHP)"
                    type="number"
                    step="0.01"
                    :error="settingsForm.errors.courier_fee"
                    required
                />
                <AppTextarea
                    v-model="settingsForm.instructions"
                    label="Delivery instructions"
                    :error="settingsForm.errors.instructions"
                    required
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="editingSettings = false">Cancel</AppButton>
                    <AppButton type="submit" icon="check" :loading="settingsForm.processing">
                        Save settings
                    </AppButton>
                </div>
            </form>
        </AppModal>
    </AuthenticatedLayout>
</template>