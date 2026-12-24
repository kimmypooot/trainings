<script setup>
import { computed, ref, watch } from 'vue';
import { Head, router, useForm } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppTextarea from '@/Components/AppTextarea.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppStageTrack from '@/Components/AppStageTrack.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppFilterChips from '@/Components/AppFilterChips.vue';
import AppModal from '@/Components/AppModal.vue';
import AppPromptModal from '@/Components/AppPromptModal.vue';
import AppConfirmModal from '@/Components/AppConfirmModal.vue';
import AppPagination from '@/Components/AppPagination.vue';
import AppTabs from '@/Components/AppTabs.vue';
import { useFilters, filteringClass } from '@/useFilters';
import { useDownload } from '@/useDownload';

const props = defineProps({
    payments: { type: Object, required: true },
    refunds: { type: Object, required: true },
    filters: { type: Object, default: () => ({}) },
    statuses: { type: Array, default: () => [] },
    methods: { type: Array, default: () => [] },
    paymentCounts: { type: Object, default: () => ({}) },
    refundCounts: { type: Object, default: () => ({}) },
    summary: { type: Object, required: true },
    refundStatuses: { type: Array, default: () => [] },
    refundPipeline: { type: Array, default: () => [] },
    paymentSettings: { type: Object, default: null },
    canEditPaymentSettings: { type: Boolean, default: false },
});

const active = ref('payments');

// Money is a currency amount, not a bare integer: thousand separators and two
// decimals everywhere it appears.
const money = (value) =>
    Number(value).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

// The stat cards lead with an amount, and a bare number there reads as a count
// — every card carries the peso sign so the unit is never in doubt.
const peso = (value) => `₱${money(value)}`;

const openRefunds = computed(() => props.summary.open_refunds ?? { count: 0, amount: 0 });

const queues = computed(() => [
    { key: 'payments', label: 'Payments', icon: 'card', count: props.summary.pending?.count ?? 0 },
    { key: 'refunds', label: 'Refunds', icon: 'arrow-left', count: openRefunds.value.count },
]);

// Server-side narrowing, mirroring the trainings index: the chips always count
// the whole queue (paymentCounts), while the rows below are what is filtered.
const search = ref(props.filters.search ?? '');
// `||`, not `??`: with nothing asked for the server sends an empty string and
// lists what is pending, and the chips have to say so.
const statusFilter = ref(props.filters.status || 'pending');
const methodFilter = ref(props.filters.method ?? '');
const refundStatusFilter = ref(props.filters.refund_status ?? '');

/*
 * Both queues come back, because both are filtered: `payments` by the search,
 * status and method, `refunds` by refund_status. Everything else on this page —
 * the chips' counts, the three money tallies, the OR settings — is deliberately
 * whole-queue and stays put.
 *
 * preserveScroll here, unlike the other registers: the refund queue sits below
 * a long payment list, so someone filtering it is already scrolled down and
 * being thrown back to the top would lose the thing they were working on.
 */
const { filtering, apply } = useFilters({
    url: '/admin/payments',
    only: ['payments', 'refunds', 'filters'],
    preserveScroll: true,
    query: () => ({
        search: search.value || undefined,
        status: statusFilter.value || undefined,
        method: methodFilter.value || undefined,
        refund_status: refundStatusFilter.value || undefined,
    }),
});

const { downloading, start } = useDownload();

/*
 * The download has to be the rows on screen, so it carries the same filters the
 * list does. Built here rather than inline in the template because both format
 * buttons need the identical string — and because `downloading === url` only
 * matches if the URL the button renders and the URL it starts are byte-for-byte
 * the same, which two hand-copied template literals will not stay.
 */
const exportUrl = (format) => {
    const params = new URLSearchParams({ format });

    if (statusFilter.value) params.set('status', statusFilter.value);
    if (methodFilter.value) params.set('method', methodFilter.value);
    if (search.value) params.set('search', search.value);

    return `/admin/exports/payments?${params}`;
};

// Only the search box waits for a pause; the chips and dropdowns are clicks.
watch(search, () => apply());
watch([statusFilter, methodFilter, refundStatusFilter], () => apply({ immediate: true }));

/*
 * The two chip strips, each paired with the counts behind it.
 *
 * Both count the whole queue rather than the filtered page — a chip reading
 * "14 rejected" is an offer to go and look at fourteen, so narrowing it with
 * the rows would make every chip but the selected one read zero.
 *
 * The payment strip has no "All": every payment is in exactly one of these
 * four states, so an unfiltered view is the three lists concatenated in an
 * order nobody chose. Refunds have more states than fit comfortably, so that
 * strip does offer one.
 */
const paymentChips = computed(() =>
    ['pending', 'verified', 'rejected', 'voided'].map((value) => ({
        value,
        label: props.statuses.find((status) => status.value === value)?.label ?? value,
        count: props.paymentCounts[value] ?? 0,
    }))
);

const refundChips = computed(() =>
    props.refundStatuses.map((status) => ({ ...status, count: props.refundCounts[status.value] ?? 0 }))
);

const refundTotal = computed(() => Object.values(props.refundCounts).reduce((sum, n) => sum + n, 0));

// Sort the rows in front of us — the page holds 25, so this is local.
const sortKey = ref(null);
const sortDir = ref('asc');

function toggleSort(key) {
    if (sortKey.value === key) {
        sortDir.value = sortDir.value === 'asc' ? 'desc' : 'asc';
    } else {
        sortKey.value = key;
        sortDir.value = 'asc';
    }
}

const sortIndicator = (key) => {
    if (sortKey.value !== key) {
        return '';
    }

    return sortDir.value === 'asc' ? ' ↑' : ' ↓';
};

// The cards have no column headings to press, so they sort from a list.
const cardSorts = [
    { value: 'participant', label: 'Participant' },
    { value: 'amount', label: 'Amount' },
    { value: 'payment_date_ts', label: 'Date paid' },
];

const sortedPayments = computed(() => {
    const rows = props.payments.data;

    if (!sortKey.value) {
        return rows;
    }

    const dir = sortDir.value === 'asc' ? 1 : -1;

    return [...rows].sort((a, b) => {
        const av = a[sortKey.value] ?? '';
        const bv = b[sortKey.value] ?? '';

        return (typeof av === 'number' ? av - bv : String(av).localeCompare(String(bv))) * dir;
    });
});

// The pipeline as far as this refund has come, in the server's own order.
const refundStages = (refund) => {
    const current = props.refundPipeline.findIndex((stage) => stage.value === refund.status);

    return props.refundPipeline.map((stage, index) => ({ label: stage.label, reached: index <= current }));
};

/**
 * Two dialogs cover all reviews: a rejection has to carry a reason, so it opens
 * the prompt; an approval is a yes/no on the spot, so it asks for confirmation
 * instead of firing the moment the button is tapped.
 */
const prompt = ref(null);
const promptBusy = ref(false);
const confirm = ref(null);
const confirmBusy = ref(false);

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
        },
        onFinish: () => {
            promptBusy.value = false;
            confirmBusy.value = false;
        },
    });

/*
 * Clearing a batch of promissory notes.
 *
 * Selection is deliberately limited to notes that are still pending, because
 * those are the only rows the endpoint will act on. Offering a checkbox beside
 * a cash payment and then reporting it as "skipped" afterwards teaches an
 * officer to distrust the count; the affordance is simply absent instead.
 */
const selected = ref([]);

const clearable = computed(() =>
    sortedPayments.value.filter((payment) => payment.status === 'pending' && payment.is_promissory)
);

const allClearableSelected = computed(
    () => clearable.value.length > 0 && selected.value.length === clearable.value.length
);

const toggleAllClearable = () => {
    selected.value = allClearableSelected.value ? [] : clearable.value.map((payment) => payment.id);
};

const bulkForm = useForm({ ids: [], remarks: '' });

const submitBulk = () => {
    bulkForm.ids = selected.value;

    bulkForm.post('/admin/payments/bulk', {
        preserveScroll: true,
        onSuccess: () => {
            selected.value = [];
            bulkForm.reset();
        },
    });
};

/*
 * Verifying is a short form rather than a bare confirmation:
 the officer is
 * holding the official receipt at that moment, and capturing its number then is
 * the only time it is free. Chasing it later means reopening a settled payment.
 *
 * The OR number and date are required for real money, and not asked for on a
 * promissory note, because no receipt exists until the money actually arrives.
 */
const verifying = ref(null);

const verifyForm = useForm({
    decision: 'verified',
    remarks: '',
    or_number: '',
    or_date: new Date().toISOString().slice(0, 10),
    prime_hrm_discount: false,
});

const startVerifying = (payment) => {
    verifying.value = payment;
    verifyForm.reset();
    verifyForm.clearErrors();
};

const submitVerify = () =>
    verifyForm.post(`/admin/payments/${verifying.value.id}/review`, {
        preserveScroll: true,
        onSuccess: () => {
            verifying.value = null;
            verifyForm.reset();
        },
    });

/*
 * The bank account participants are told to deposit into. One settings row
 * feeds every approval notification and payment prompt, so this modal is the
 * only place it is edited.
 */
const editingSettings = ref(false);

const settingsForm = useForm({
    bank_name: '',
    account_name: '',
    account_number: '',
    instructions: '',
});

const openSettings = () => {
    settingsForm.reset();
    settingsForm.clearErrors();
    settingsForm.bank_name = props.paymentSettings?.bank_name ?? '';
    settingsForm.account_name = props.paymentSettings?.account_name ?? '';
    settingsForm.account_number = props.paymentSettings?.account_number ?? '';
    settingsForm.instructions = props.paymentSettings?.instructions ?? '';
    editingSettings.value = true;
};

const closeSettings = () => {
    editingSettings.value = false;
    settingsForm.reset();
};

const submitSettings = () =>
    settingsForm.post('/admin/payments/settings', {
        preserveScroll: true,
        onSuccess: closeSettings,
    });

const rejectPayment = (payment) => {
    prompt.value = {
        title: 'Reject this payment',
        description: 'The participant sees this reason and can submit a corrected proof of payment.',
        label: 'Reason for rejection',
        confirmLabel: 'Reject payment',
        minLength: 10,
        onConfirm: (remarks) => post(`/admin/payments/${payment.id}/review`, { decision: 'rejected', remarks }),
    };
};

// Only ever one forward move is offered, and the server checks the stage we
// send against the live one — so a tab left open overnight cannot skip a claim
// past a stage someone else already moved it through.
const advanceRefund = (refund) => {
    confirm.value = {
        title: `Move to ${refund.next_stage.label}?`,
        description:
            refund.next_stage.value === 'refunded'
                ? `This records ₱${money(refund.amount)} as released to ${refund.participant}. It cannot be undone.`
                : `${refund.request_code} moves to ${refund.next_stage.label}. ${refund.participant} is notified.`,
        confirmLabel: `Move to ${refund.next_stage.label}`,
        onConfirm: () =>
            post(`/admin/refunds/${refund.id}/review`, {
                decision: 'advance',
                target: refund.next_stage.value,
            }),
    };
};

const rejectRefund = (refund) => {
    prompt.value = {
        title: 'Decline this refund',
        description: `The participant is shown this reason for the declined ₱${money(refund.amount)} refund.`,
        label: 'Reason for declining',
        confirmLabel: 'Decline refund',
        minLength: 10,
        onConfirm: (reason) =>
            post(`/admin/refunds/${refund.id}/review`, {
                decision: 'reject',
                rejection_reason: reason,
            }),
    };
};
</script>

<template>
    <Head title="Payments" />

    <AuthenticatedLayout title="Payments" current="admin-payments">
        <div class="mx-auto max-w-7xl space-y-5">
            <div class="relative">
                <AppTabs v-model="active" :tabs="queues" variant="underline" aria-label="Payments and refunds" />
                <AppButton
                    v-if="canEditPaymentSettings"
                    variant="ghost"
                    size="sm"
                    icon="card"
                    class="mt-4 lg:absolute lg:right-0 lg:bottom-2 lg:mt-0"
                    @click="openSettings"
                >
                    Bank deposit details
                </AppButton>
            </div>

            <!-- What is in motion right now, for the officer and end-of-day
                 reconciliation alike. Amounts lead, counts ride along. -->
            <div class="grid grid-cols-2 gap-3 sm:gap-4 lg:grid-cols-4">
                <!--
                    The count moves out of the label and into the caption. It
                    was reading as part of the tile's name — "Pending · 9
                    payment(s)" — where a glance took the 9 for the figure and
                    the amount beside it for something else.
                -->
                <AppStatTile
                    label="For Verification"
                    :value="peso(summary.pending?.amount ?? 0)"
                    :caption="`${summary.pending?.count ?? 0} payment${(summary.pending?.count ?? 0) === 1 ? '' : 's'} to verify`"
                    icon="clock"
                    :tone="(summary.pending?.count ?? 0) > 0 ? 'warning' : 'success'"
                />
                <AppStatTile
                    label="Collected"
                    :value="peso(summary.verified?.amount ?? 0)"
                    :caption="`${summary.verified?.count ?? 0} verified`"
                    icon="card"
                    tone="success"
                />
                <AppStatTile
                    label="Returned"
                    :value="peso(summary.rejected?.amount ?? 0)"
                    :caption="`${summary.rejected?.count ?? 0} sent back`"
                    icon="close"
                />
                <AppStatTile
                    label="Open Refunds"
                    :value="peso(openRefunds.amount)"
                    :caption="`${openRefunds.count} still in the pipeline`"
                    icon="arrow-left"
                    :tone="openRefunds.count > 0 ? 'warning' : 'success'"
                />
            </div>

            <template v-if="active === 'payments'">
                <!-- Find and narrow. Rows re-query the server; the chips count
                     the whole queue so their numbers never move under a filter. -->
                <div class="flex flex-col gap-3 lg:flex-row lg:items-center">
                    <AppInput
                        v-model="search"
                        label=""
                        type="search"
                        placeholder="Name, training, OR number or reference"
                        aria-label="Find payments"
                        class="lg:max-w-sm lg:flex-1"
                    />

                    <AppSelect
                        v-model="methodFilter"
                        label=""
                        :options="methods"
                        placeholder="All methods"
                        class="w-full lg:w-52"
                        aria-label="Filter by payment method"
                    />

                    <div class="flex flex-wrap gap-2 lg:ml-auto">
                        <AppButton
                            v-for="format in ['csv', 'xlsx']"
                            :key="format"
                            :href="exportUrl(format)"
                            variant="ghost"
                            size="sm"
                            icon="download"
                            external
                            :loading="downloading === exportUrl(format)"
                            @click.prevent="start(exportUrl(format))"
                        >
                            {{ format === 'csv' ? 'CSV' : 'Excel' }}
                        </AppButton>
                    </div>
                </div>

                <AppFilterChips
                    v-model="statusFilter"
                    :options="paymentChips"
                    aria-label="Filter by payment status"
                />

                <!--
                     The results dim while a filtered visit is out. The controls above stay
                     live — narrowing further mid-request is the normal thing to do — but
                     these rows are already superseded, so they stop taking clicks until
                     they have been redrawn.
                -->
                <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                    <AppCard title="Payment Verification" :padded="payments.data.length > 0">
                        <AppEmptyState
                            v-if="!payments.data.length"
                            title="Nothing to verify"
                            description="Payments submitted by participants appear here."
                            icon="card"
                        />

                        <template v-else>
                            <!--
                                The batch bar appears only once something is
                                selected, so the screen is unchanged for an officer
                                working the queue one payment at a time — which is
                                still the normal day. It is a walk-in event that
                                leaves two hundred notes behind, not a Tuesday.
                            -->
                            <div
                                v-if="selected.length"
                                class="mb-4 flex flex-wrap items-center gap-3 rounded-xl border border-info/30 bg-info-soft px-4 py-3"
                            >
                                <p class="text-sm font-semibold text-csc-ink">
                                    {{ selected.length }} promissory note{{ selected.length === 1 ? '' : 's' }} selected
                                </p>

                                <AppInput
                                    v-model="bulkForm.remarks"
                                    class="min-w-56 flex-1"
                                    placeholder="Remarks (optional)"
                                    aria-label="Remarks recorded on every note in this batch"
                                />

                                <AppButton :disabled="bulkForm.processing" @click="submitBulk">
                                    {{ bulkForm.processing ? 'Verifying…' : 'Verify selected' }}
                                </AppButton>

                                <AppButton variant="ghost" @click="selected = []">Cancel</AppButton>

                                <!--
                                    Said before the click, not after. Verifying a
                                    note confirms the slot and mails the
                                    participant, and unlike the roster's bulk
                                    actions there is no undo window behind it.
                                -->
                                <p class="w-full text-xs text-csc-ink-subtle">
                                    Each note is verified and its registration confirmed. The fee stays
                                    outstanding until the money is collected, and this cannot be undone.
                                </p>
                            </div>

                            <!-- Desktop table -->
                            <!--
                                Waits for xl, and pairs related facts in one
                                cell: as eight columns this ran wider than its
                                card and Reject was off the right-hand edge.
                            -->
                            <div class="-mx-5 hidden overflow-x-auto sm:-mx-6 xl:block">
                                <table
                                    class="data-table w-full text-left text-sm [&_:where(th,td)]:px-4 [&_td]:py-4 [&_td]:align-top [&_td]:wrap-anywhere"
                                >
                                    <thead class="border-y border-csc-line bg-csc-blue-tint/60 text-xs uppercase">
                                        <tr>
                                            <th scope="col" class="w-10 py-3">
                                                <input
                                                    v-if="clearable.length"
                                                    type="checkbox"
                                                    class="size-4 rounded border-csc-line text-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                                                    :checked="allClearableSelected"
                                                    :aria-label="allClearableSelected ? 'Clear selection' : 'Select every pending promissory note'"
                                                    @change="toggleAllClearable"
                                                />
                                            </th>
                                            <th scope="col" class="py-3 font-semibold text-csc-ink-muted">
                                                <button
                                                    type="button"
                                                    class="uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                    @click="toggleSort('participant')"
                                                >
                                                    Participant{{ sortIndicator('participant') }}
                                                </button>
                                            </th>
                                            <th scope="col" class="py-3 font-semibold text-csc-ink-muted">
                                                <button
                                                    type="button"
                                                    class="uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                    @click="toggleSort('amount')"
                                                >
                                                    Amount{{ sortIndicator('amount') }}
                                                </button>
                                            </th>
                                            <th scope="col" class="py-3 font-semibold text-csc-ink-muted">
                                                <button
                                                    type="button"
                                                    class="uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                    @click="toggleSort('payment_date_ts')"
                                                >
                                                    Paid on{{ sortIndicator('payment_date_ts') }}
                                                </button>
                                                <span aria-hidden="true"> / </span>Proof
                                            </th>
                                            <th scope="col" class="py-3 font-semibold text-csc-ink-muted">
                                                <button
                                                    type="button"
                                                    class="uppercase hover:text-csc-ink focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                    @click="toggleSort('status')"
                                                >
                                                    Status{{ sortIndicator('status') }}
                                                </button>
                                                <span aria-hidden="true"> / </span>Receipt
                                            </th>
                                            <th scope="col" class="py-3 font-semibold text-csc-ink-muted text-right">
                                                Decision
                                            </th>
                                        </tr>
                                    </thead>
                                    <tbody class="divide-y divide-csc-line">
                                        <tr v-for="payment in sortedPayments" :key="payment.id">
                                            <td>
                                                <input
                                                    v-if="payment.status === 'pending' && payment.is_promissory"
                                                    v-model="selected"
                                                    type="checkbox"
                                                    :value="payment.id"
                                                    class="size-4 rounded border-csc-line text-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                                                    :aria-label="`Select the promissory note for ${payment.participant}`"
                                                />
                                            </td>
                                            <td>
                                                <p class="font-medium text-csc-ink">{{ payment.participant }}</p>
                                                <p class="mt-0.5 text-csc-ink-muted">{{ payment.training }}</p>
                                                <p v-if="payment.charge_to" class="mt-0.5 text-xs text-csc-ink-subtle">
                                                    Charged to: {{ payment.charge_to }}
                                                </p>
                                            </td>
                                            <td class="w-36">
                                                <p class="text-base font-semibold text-csc-ink">₱{{ money(payment.amount) }}</p>
                                                <p class="text-xs text-csc-ink-subtle">{{ payment.method }}</p>
                                                <!--
                                                    Both figures, because the gross
                                                    is what the report reconciles on
                                                    and the net is what arrived.
                                                -->
                                                <p
                                                    v-if="payment.prime_hrm_discount"
                                                    class="mt-0.5 text-2xs font-medium text-warning"
                                                    :title="`Full fee ₱${money(payment.gross_amount)}, PRIME-HRM discount ₱${money(payment.discount_amount)}`"
                                                >
                                                    PRIME-HRM −₱{{ money(payment.discount_amount) }}
                                                </p>
                                            </td>
                                            <!-- What the officer checks before deciding, in one place. -->
                                            <td class="w-42">
                                                <p class="text-csc-ink">{{ payment.payment_date }}</p>
                                                <p v-if="payment.reference_number" class="mt-0.5 text-xs text-csc-ink-subtle">
                                                    Ref {{ payment.reference_number }}
                                                </p>
                                                <a
                                                    v-if="payment.proof_url"
                                                    :href="payment.proof_url"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="mt-1.5 inline-flex items-center gap-1.5 rounded text-xs font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                >
                                                    <AppIcon name="eye" size="sm" />
                                                    View proof
                                                </a>
                                                <!--
                                                    An online transfer recorded with
                                                    no slip. Accepted from the
                                                    participant, raised here — icon
                                                    and label, never colour alone.
                                                -->
                                                <span
                                                    v-else-if="payment.proof_missing"
                                                    class="mt-1.5 inline-flex items-center gap-1.5 rounded-full bg-warning-soft px-2 py-0.5 text-xs font-semibold text-warning"
                                                >
                                                    <AppIcon name="warning" size="sm" />
                                                    No proof
                                                </span>
                                            </td>
                                            <td class="w-44">
                                                <AppBadge :status="payment.status" :label="payment.status_label" />
                                                <p v-if="payment.or_number" class="mt-1.5 text-xs text-csc-ink-subtle">
                                                    <span class="font-mono text-csc-ink">OR {{ payment.or_number }}</span>
                                                    · {{ payment.or_date }}
                                                    <span v-if="payment.collecting_officer" class="block">
                                                        {{ payment.collecting_officer }}
                                                    </span>
                                                </p>
                                                <p v-if="payment.rejection_reason" class="mt-1.5 text-xs text-danger">
                                                    {{ payment.rejection_reason }}
                                                </p>
                                                <p v-if="payment.remarks" class="mt-1.5 text-xs text-csc-ink-subtle">
                                                    {{ payment.remarks }}
                                                </p>
                                            </td>
                                            <!--
                                                The one action cell that is not
                                                AppRowActions, and deliberately.
                                                Verify and Reject are the decision
                                                this screen exists for and they move
                                                money, so they stay full labelled
                                                buttons. An icon-only
                                                row here would hide the two controls
                                                that most need to be unmistakable.
                                            -->
                                            <td class="w-60">
                                                <div
                                                    v-if="payment.status === 'pending'"
                                                    class="flex justify-end gap-2 whitespace-nowrap"
                                                >
                                                    <AppButton size="sm" icon="check" @click="startVerifying(payment)">
                                                        Verify
                                                    </AppButton>
                                                    <AppButton size="sm" variant="ghost" icon="close" @click="rejectPayment(payment)">
                                                        Reject
                                                    </AppButton>
                                                </div>
                                                <p v-else class="text-right text-xs text-csc-ink-subtle">
                                                    {{ payment.verified_by ? `Reviewed by ${payment.verified_by}` : '—' }}
                                                </p>
                                            </td>
                                        </tr>
                                    </tbody>
                                </table>
                            </div>

                            <!-- The same rows as cards, until the table fits. -->
                            <AppSelect
                                :model-value="sortKey ?? ''"
                                label=""
                                :options="cardSorts"
                                placeholder="Newest first"
                                aria-label="Sort payments"
                                class="mb-3 ml-auto w-44 xl:hidden"
                                @update:model-value="((sortKey = $event || null), (sortDir = 'asc'))"
                            />
                            <ul class="grid gap-3 lg:grid-cols-2 xl:hidden">
                                <li
                                    v-for="payment in sortedPayments"
                                    :key="payment.id"
                                    class="flex flex-col rounded-xl border border-csc-line p-4"
                                >
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0 wrap-anywhere">
                                            <!--
                                                A batch of notes could only be
                                                selected from the table before.
                                            -->
                                            <label
                                                v-if="payment.status === 'pending' && payment.is_promissory"
                                                class="mb-2 flex items-center gap-2 text-xs font-medium text-csc-ink-muted"
                                            >
                                                <input
                                                    v-model="selected"
                                                    type="checkbox"
                                                    :value="payment.id"
                                                    class="size-4 rounded border-csc-line text-csc-blue focus:outline-2 focus:outline-offset-1 focus:outline-csc-blue"
                                                    :aria-label="`Select the promissory note for ${payment.participant}`"
                                                />
                                                Select this note
                                            </label>
                                            <p class="font-semibold text-csc-ink">{{ payment.participant }}</p>
                                            <p class="mt-0.5 text-sm text-csc-ink-subtle">{{ payment.training }}</p>
                                            <p class="mt-3 text-xl font-bold text-csc-blue">₱{{ money(payment.amount) }}</p>
                                            <p class="mt-0.5 text-sm text-csc-ink-muted">
                                                {{ payment.method }}, {{ payment.payment_date }}
                                            </p>
                                            <p
                                                v-if="payment.prime_hrm_discount"
                                                class="text-xs font-medium text-warning"
                                            >
                                                PRIME-HRM 20% — ₱{{ money(payment.gross_amount) }} less
                                                ₱{{ money(payment.discount_amount) }}
                                            </p>
                                            <p v-if="payment.reference_number" class="text-xs text-csc-ink-subtle">
                                                Ref {{ payment.reference_number }}
                                            </p>
                                            <p v-if="payment.charge_to" class="text-xs text-csc-ink-subtle">
                                                Charged to: {{ payment.charge_to }}
                                            </p>
                                        </div>
                                        <AppBadge :status="payment.status" :label="payment.status_label" class="shrink-0" />
                                    </div>

                                    <p v-if="payment.rejection_reason" class="mt-3 text-sm text-danger">
                                        {{ payment.rejection_reason }}
                                    </p>

                                    <p v-if="payment.remarks" class="mt-1.5 text-xs text-csc-ink-subtle">
                                        {{ payment.remarks }}
                                    </p>

                                    <p v-if="payment.or_number" class="mt-2 text-sm text-csc-ink">
                                        <span class="text-csc-ink-subtle">OR</span>
                                        <span class="font-mono">{{ payment.or_number }}</span>
                                        <span v-if="payment.or_date" class="text-csc-ink-subtle"> · {{ payment.or_date }}</span>
                                        <span v-if="payment.collecting_officer" class="text-csc-ink-subtle">
                                            · issued by {{ payment.collecting_officer }}
                                        </span>
                                    </p>

                                    <p v-if="payment.verified_by" class="mt-1.5 text-xs text-csc-ink-subtle">
                                        Reviewed by {{ payment.verified_by }}
                                    </p>

                                    <div class="mt-auto flex flex-wrap items-center gap-2 pt-4">
                                        <a
                                            v-if="payment.proof_url"
                                            :href="payment.proof_url"
                                            target="_blank"
                                            rel="noopener noreferrer"
                                            class="inline-flex items-center gap-2 rounded-lg border border-csc-blue/30 px-4 py-2 text-sm font-semibold text-csc-blue transition-colors duration-150 hover:border-csc-blue hover:bg-csc-blue-tint focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        >
                                            <AppIcon name="eye" size="sm" class="shrink-0" />
                                            View proof
                                        </a>

                                        <!-- See the table above: expected, absent. -->
                                        <span
                                            v-else-if="payment.proof_missing"
                                            class="inline-flex items-center gap-2 rounded-lg bg-warning-soft px-4 py-2 text-sm font-semibold text-warning"
                                        >
                                            <AppIcon name="warning" size="sm" class="shrink-0" />
                                            No proof uploaded
                                        </span>

                                        <template v-if="payment.status === 'pending'">
                                            <AppButton size="sm" icon="check" @click="startVerifying(payment)">
                                                Verify
                                            </AppButton>
                                            <AppButton size="sm" variant="ghost" icon="close" @click="rejectPayment(payment)">
                                                Reject
                                            </AppButton>
                                        </template>
                                    </div>
                                </li>
                            </ul>
                        </template>
                    </AppCard>

                    <AppPagination :pagination="payments" label="payments" class="pt-1" />
                </div>
            </template>

            <template v-else>
                <AppFilterChips
                    :model-value="refundStatusFilter === '' ? null : refundStatusFilter"
                    :options="refundChips"
                    aria-label="Filter by refund status"
                    allow-all
                    :all-count="refundTotal"
                    @update:model-value="refundStatusFilter = $event ?? ''"
                />

                <!--
                     The results dim while a filtered visit is out. The controls above stay
                     live — narrowing further mid-request is the normal thing to do — but
                     these rows are already superseded, so they stop taking clicks until
                     they have been redrawn.
                -->
                <div :class="filteringClass(filtering)" :aria-busy="filtering" class="space-y-5">
                    <AppCard v-if="!refunds.data.length" title="Refund Requests" :padded="false">
                        <AppEmptyState
                            title="No refund requests"
                            description="Claims against verified payments appear here."
                            icon="arrow-left"
                        />
                    </AppCard>

                    <template v-else>
                        <h2 class="sr-only">Refund requests</h2>
                        <ul class="space-y-4">
                            <li
                                v-for="refund in refunds.data"
                                :key="refund.id"
                                class="overflow-hidden rounded-xl border border-csc-line bg-white shadow-sm lg:grid lg:grid-cols-[minmax(0,1fr)_19rem]"
                            >
                                <!-- The claim: who, why, and how far it has come. -->
                                <div class="p-5 sm:p-6">
                                    <div class="flex items-start justify-between gap-3">
                                        <div class="min-w-0">
                                            <h3 class="font-semibold text-csc-ink">{{ refund.participant }}</h3>
                                            <p class="mt-0.5 text-sm text-csc-ink-muted">{{ refund.training }}</p>
                                            <p class="mt-0.5 text-xs text-csc-ink-subtle">
                                                <span class="font-mono">{{ refund.request_code }}</span>, sent
                                                {{ refund.submitted_at }}
                                            </p>
                                        </div>
                                        <AppBadge :status="refund.status" class="shrink-0" />
                                    </div>

                                    <p class="mt-4 text-sm leading-relaxed text-csc-ink">{{ refund.reason }}</p>

                                    <!-- Drawn from the same ordered stages the server uses. -->
                                    <AppStageTrack
                                        v-if="refund.status !== 'rejected'"
                                        :stages="refundStages(refund)"
                                        aria-label="Refund pipeline"
                                        class="mt-5"
                                    />
                                    <p
                                        v-else-if="refund.rejection_reason"
                                        class="mt-4 rounded-lg bg-danger-soft px-3 py-2.5 text-sm text-danger"
                                    >
                                        Declined: {{ refund.rejection_reason }}
                                    </p>

                                    <!--
                                        The trail, not just the latest remark. On a claim
                                        that has crossed two units, "who moved this and
                                        when" is the question that actually gets asked.
                                    -->
                                    <details v-if="refund.trail.length > 1" class="mt-4">
                                        <summary
                                            class="w-fit cursor-pointer rounded py-1 text-xs font-medium text-csc-blue focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                        >
                                            History ({{ refund.trail.length }})
                                        </summary>
                                        <ol class="mt-2 space-y-1.5 border-l-2 border-csc-line pl-3">
                                            <li v-for="(entry, index) in refund.trail" :key="index" class="text-xs">
                                                <span class="font-medium text-csc-ink">{{ entry.to }}</span>
                                                <span class="text-csc-ink-subtle"> · {{ entry.actor }} · {{ entry.at }}</span>
                                                <p v-if="entry.notes" class="text-csc-ink-muted">{{ entry.notes }}</p>
                                            </li>
                                        </ol>
                                    </details>
                                </div>

                                <!-- What MSD needs to release the money, and the decision. -->
                                <div
                                    class="flex flex-col border-t border-csc-line bg-csc-blue-tint/40 p-5 sm:p-6 lg:border-t-0 lg:border-l"
                                >
                                    <p class="text-2xl font-bold text-csc-blue">₱{{ money(refund.amount) }}</p>
                                    <dl class="mt-3 space-y-2 text-sm wrap-anywhere">
                                        <div>
                                            <dt class="text-xs text-csc-ink-subtle">Pay to</dt>
                                            <dd class="font-medium text-csc-ink">{{ refund.account_name || '—' }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs text-csc-ink-subtle">Bank</dt>
                                            <dd class="text-csc-ink">{{ refund.bank_name || '—' }}</dd>
                                        </div>
                                        <div>
                                            <dt class="text-xs text-csc-ink-subtle">Account no.</dt>
                                            <dd class="font-mono text-csc-ink">{{ refund.account_number || '—' }}</dd>
                                        </div>
                                        <div v-if="refund.proof_url">
                                            <dt class="sr-only">Proof</dt>
                                            <dd>
                                                <a
                                                    :href="refund.proof_url"
                                                    target="_blank"
                                                    rel="noopener noreferrer"
                                                    class="inline-flex items-center gap-1.5 rounded text-sm font-semibold text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                                >
                                                    <AppIcon name="eye" size="sm" />
                                                    View proof
                                                </a>
                                            </dd>
                                        </div>
                                    </dl>

                                    <div v-if="refund.can_act" class="mt-auto flex flex-col gap-2 pt-5">
                                        <AppButton v-if="refund.next_stage" size="sm" icon="check" @click="advanceRefund(refund)">
                                            Move to {{ refund.next_stage.label }}
                                        </AppButton>
                                        <AppButton size="sm" variant="ghost" icon="close" @click="rejectRefund(refund)">
                                            Decline
                                        </AppButton>
                                    </div>
                                </div>
                            </li>
                        </ul>
                    </template>

                    <AppPagination :pagination="refunds" label="refunds" class="pt-1" />
                </div>
            </template>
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
            :open="verifying !== null"
            title="Verify this payment"
            :subtitle="
                verifying
                    ? `${verifying.participant} paid ₱${money(verifying.amount)} for “${verifying.training}”.`
                    : undefined
            "
            @close="verifying = null"
        >
            <form class="space-y-4" @submit.prevent="submitVerify">
                <!--
                    Required for real money — verifying it issues the receipt,
                    and the server refuses without both. A promissory note has
                    no receipt yet, so the fields are not shown for one.
                -->
                <div v-if="!verifying?.is_promissory" class="grid gap-4 sm:grid-cols-2">
                    <AppInput
                        v-model="verifyForm.or_number"
                        label="OR number"
                        hint="From the official receipt issued for this payment."
                        :error="verifyForm.errors.or_number"
                        required
                    />
                    <AppInput
                        v-model="verifyForm.or_date"
                        label="OR date"
                        type="date"
                        :error="verifyForm.errors.or_date"
                        required
                    />
                </div>
                <p
                    v-else
                    class="rounded-lg border border-csc-line bg-csc-blue-tint/30 p-3 text-sm text-csc-ink-muted"
                >
                    This is a promissory note, so no official receipt is issued yet. Record the OR when the
                    participant actually pays.
                </p>

                <AppInput
                    v-model="verifyForm.remarks"
                    label="Remarks"
                    hint="Optional. Recorded against the payment."
                    :error="verifyForm.errors.remarks"
                />

                <!--
                    Unlike a counter payment, the amount here is already fixed —
                    the money has moved. Ticking this records *why* it fell
                    short of the full fee; the server refuses if the two do not
                    reconcile, because an overpayment is a discrepancy rather
                    than something to annotate.
                -->
                <div class="rounded-lg border border-csc-line bg-csc-blue-tint/30 p-3">
                    <label class="flex items-start gap-3 text-sm text-csc-ink">
                        <input
                            v-model="verifyForm.prime_hrm_discount"
                            type="checkbox"
                            class="mt-0.5 size-4 shrink-0 rounded border-csc-line accent-csc-blue"
                        />
                        <span class="leading-relaxed">
                            Paid under the PRIME-HRM 20% discount — this payment is the discounted
                            fee, not the full one.
                        </span>
                    </label>
                    <p v-if="verifyForm.errors.prime_hrm_discount" class="mt-2 text-xs font-medium text-danger">
                        {{ verifyForm.errors.prime_hrm_discount }}
                    </p>
                </div>

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="verifying = null">Cancel</AppButton>
                    <AppButton type="submit" icon="check" :loading="verifyForm.processing">
                        Verify payment
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <!--
            The bank-deposit details. This row is what the approval email and the
            participant payment prompt print, so the modal explains that editing
            it changes every future notification at once.
        -->
        <AppModal
            :open="editingSettings"
            title="Bank deposit details"
            subtitle="Participants are told to pay training fees into this account. Saving updates every approval notification and payment prompt."
            @close="closeSettings"
        >
            <form class="space-y-4" @submit.prevent="submitSettings">
                <AppInput
                    v-model="settingsForm.bank_name"
                    label="Bank"
                    placeholder="e.g. Land Bank of the Philippines"
                    :error="settingsForm.errors.bank_name"
                    required
                />
                <AppInput
                    v-model="settingsForm.account_name"
                    label="Account name"
                    :error="settingsForm.errors.account_name"
                    required
                />
                <AppInput
                    v-model="settingsForm.account_number"
                    label="Account number"
                    :error="settingsForm.errors.account_number"
                    required
                />
                <AppTextarea
                    v-model="settingsForm.instructions"
                    label="Instructions"
                    hint="Optional. Extra guidance shown with the account, e.g. how to mark a deposit."
                    :rows="3"
                    :error="settingsForm.errors.instructions"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="closeSettings">Cancel</AppButton>
                    <AppButton type="submit" :loading="settingsForm.processing">Save</AppButton>
                </div>
            </form>
        </AppModal>
    </AuthenticatedLayout>
</template>
