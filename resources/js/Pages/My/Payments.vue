<script setup>
import { computed, ref } from 'vue';
import { Head, Link, useForm, usePage } from '@inertiajs/vue3';
import AuthenticatedLayout from '@/Layouts/AuthenticatedLayout.vue';
import AppCard from '@/Components/AppCard.vue';
import AppBadge from '@/Components/AppBadge.vue';
import AppButton from '@/Components/AppButton.vue';
import AppIcon from '@/Components/AppIcon.vue';
import AppInput from '@/Components/AppInput.vue';
import AppTextarea from '@/Components/AppTextarea.vue';
import AppSelect from '@/Components/AppSelect.vue';
import AppAlert from '@/Components/AppAlert.vue';
import AppDateTile from '@/Components/AppDateTile.vue';
import AppEmptyState from '@/Components/AppEmptyState.vue';
import AppHelpLink from '@/Components/AppHelpLink.vue';
import AppRowActions from '@/Components/AppRowActions.vue';
import AppStageTrack from '@/Components/AppStageTrack.vue';
import AppStatTile from '@/Components/AppStatTile.vue';
import AppFileField from '@/Components/AppFileField.vue';
import AppModal from '@/Components/AppModal.vue';
import { formatDateRange } from '@/dateRange';

const props = defineProps({
    payments: { type: Array, required: true },
    awaitingPayment: { type: Array, required: true },
    methods: { type: Array, required: true },
    physical_or_settings: { type: Object, default: null },
    physical_or_pipeline: { type: Array, default: () => [] },
    payment_settings: { type: Object, default: null },
    // The one office that can take this participant's payment in person.
    pay_at: { type: String, required: true },
});

// The issuing office, for the refund notice that tells a participant where to
// post their original receipt. Typed in as Regional Office VIII, it would have
// sent another region's participants' documents to the wrong province.
const office = computed(() => usePage().props.office);

/*
 * What the money adds up to.
 *
 * The page listed every fee owed and every payment made and totalled neither,
 * so a participant on four trainings had to add the fees up themselves to
 * answer the only question they came here with — how much do I owe. The
 * amounts are already on the page; nothing is fetched for these.
 *
 * Three figures, in the order the question is asked: what is owed, what is
 * waiting on CSC, and what is settled. Nothing here restates a control, which
 * is the test — this page has no filters, and the section headings say what a
 * list *is*, not what it comes to.
 */
const owed = computed(() =>
    props.awaitingPayment.reduce((sum, item) => sum + Number(item.amount), 0)
);

const underReview = computed(() =>
    props.payments
        .filter((payment) => payment.status === 'pending')
        .reduce((sum, payment) => sum + Number(payment.amount), 0)
);

const verified = computed(() =>
    props.payments
        // A promissory note is accepted, but no money has arrived.
        .filter((payment) => payment.status === 'verified' && !payment.is_note)
        .reduce((sum, payment) => sum + Number(payment.amount), 0)
);

/*
 * What each row offers, built once.
 *
 * "View proof" was a bare underlined anchor sitting beside two ghost buttons —
 * three controls in three different weights on one line, with the least
 * important of them styled as the only piece of body text. AppRowActions gives
 * them one shape, the same one the admin screens use, and the card layout keeps
 * every label visible because this is read on a phone as often as not.
 *
 * The proof link stays an `external` action: it is a file served by a download
 * controller, and Inertia would try to render the PDF as a page.
 */
// Correcting a rejected payment, and claiming a refund on a verified one, are
// not one option among several — each is the one thing standing between a
// participant and money that is stuck, so both get their own button rather
// than sitting in this row at the same weight as "View proof". See the
// "Correct and resubmit" and "Request refund" AppButtons in the template.
// The two conditions are mutually exclusive (a payment is either Rejected or
// Verified, never both), so they never compete for the same spot.
const paymentActions = (payment) => {
    const actions = [];

    if (payment.proof_url) {
        actions.push({ label: 'View proof', icon: 'eye', href: payment.proof_url, external: true });
    }

    if (payment.can_request_physical_or) {
        actions.push({ label: 'Request physical OR', icon: 'document', onClick: () => startPhysicalOr(payment) });
    }

    return actions;
};

const paying = ref(null);

const form = useForm({
    amount: '',
    payment_method: 'online',
    payment_date: '',
    reference_number: '',
    proof: null,
});

const isPromissory = computed(() => form.payment_method === 'promissory');
const isOnlineTransfer = computed(() => form.payment_method === 'online');
// A fee already paid in person — most often at a field office — that never
// made it into a registration here. The OR number is what lets staff go
// looking for it, so it is asked for only in this one case.
const isOfficialReceipt = computed(() => form.payment_method === 'official_receipt');
const isCashDepositSlip = computed(() => form.payment_method === 'cash_deposit_slip');
const isCheckDepositSlip = computed(() => form.payment_method === 'check_deposit_slip');

// Whether this method has nothing else standing behind it — read off the
// method list the server sent so the file field's "required" state can never
// drift from what PaymentController::store() actually enforces.
const proofRequired = computed(
    () => props.methods.find((method) => method.value === form.payment_method)?.requires_proof ?? false
);

const proofLabel = computed(() => {
    if (isPromissory.value) return 'Signed Promissory Note';
    if (isOfficialReceipt.value) return 'Photo of the Official Receipt';
    if (isCashDepositSlip.value) return 'Cash Deposit Slip';
    if (isCheckDepositSlip.value) return 'Check Deposit Slip';

    return 'Proof of Payment';
});

const proofHint = computed(() => {
    if (isOfficialReceipt.value) {
        return 'A clear photo of the physical receipt, front side up — the OR number, amount, and date must all be readable. PDF or image, up to 5 MB.';
    }

    return proofRequired.value
        ? 'Required — this is what CSC matches against the bank record, and a submission without one is refused. PDF or image, up to 5 MB. Only you and CSC finance staff can open it.'
        : 'PDF or image, up to 5 MB. Only you and CSC finance staff can open it.';
});

const proofPreviewHint = computed(() =>
    isOfficialReceipt.value
        ? 'Check that the OR number, amount and date are all sharp and readable.'
        : 'Check that the amount, date and reference number are all sharp and readable — a blurry or cropped photo will delay verification.'
);

// Offered only where the training was published as accepting one. The server
// applies the same rule — this keeps the option from appearing where it would
// only be rejected.
const availableMethods = computed(() =>
    props.methods.filter((method) => method.value !== 'promissory' || paying.value?.accepts_promissory)
);

const startPaying = (item) => {
    paying.value = item;
    form.reset();
    form.amount = item.amount;
};

const submit = () =>
    form.post(`/my/registrations/${paying.value.registration_id}/payments`, {
        forceFormData: true,
        // A refused file must not scroll its own error message out of sight.
        preserveScroll: 'errors',
        onSuccess: () => {
            paying.value = null;
            form.reset();
        },
    });

/*
 * Correcting a rejected payment.
 *
 * The wrong screenshot, a mistyped reference number — a mistake the
 * participant can see for themselves, and until this existed the only way
 * back from a rejection was asking the office to intervene, or filing a
 * whole second payment and leaving the wrong one sitting in the history
 * unexplained. A separate form and modal rather than reusing `form`/`paying`
 * above: that pair belongs to a registration with no payment yet, this one
 * belongs to a payment that already has an id and a rejection reason to
 * show alongside the fields.
 */
const resubmitting = ref(null);

const resubmitForm = useForm({
    amount: '',
    payment_method: 'online',
    payment_date: '',
    reference_number: '',
    proof: null,
});

const resubmitIsPromissory = computed(() => resubmitForm.payment_method === 'promissory');
const resubmitIsOnlineTransfer = computed(() => resubmitForm.payment_method === 'online');
const resubmitIsOfficialReceipt = computed(() => resubmitForm.payment_method === 'official_receipt');
const resubmitIsCashDepositSlip = computed(() => resubmitForm.payment_method === 'cash_deposit_slip');
const resubmitIsCheckDepositSlip = computed(() => resubmitForm.payment_method === 'check_deposit_slip');

const resubmitAvailableMethods = computed(() =>
    props.methods.filter(
        (method) => method.value !== 'promissory' || resubmitting.value?.training.accepts_promissory
    )
);

// Mirrors PaymentController::resubmit()'s own rule: forced only when the
// method has nothing else standing behind it *and* nothing is on record yet
// — a payment already carrying a file is never made to re-attach one just to
// correct an unrelated field.
const resubmitProofRequired = computed(() => {
    const required = props.methods.find((method) => method.value === resubmitForm.payment_method)
        ?.requires_proof ?? false;

    return required && !resubmitting.value?.proof_url;
});

const resubmitProofLabel = computed(() => {
    if (resubmitIsPromissory.value) return 'Signed Promissory Note';
    if (resubmitIsOfficialReceipt.value) return 'Photo of the Official Receipt';
    if (resubmitIsCashDepositSlip.value) return 'Cash Deposit Slip';
    if (resubmitIsCheckDepositSlip.value) return 'Check Deposit Slip';

    return 'Proof of Payment';
});

const resubmitProofHint = computed(() => {
    if (resubmitProofRequired.value) {
        return 'Required — this is what CSC matches against the bank record, and a submission without one is refused. PDF or image, up to 5 MB.';
    }

    // Optional otherwise: a rejection can be about the amount or the
    // reference number alone, with nothing wrong with the file already on
    // it, so the hint says what happens when nothing is attached rather than
    // demanding a re-upload of a document that was never the problem.
    return resubmitting.value?.proof_url
        ? 'Leave this blank to keep the file already on this payment, or attach a replacement. PDF or image, up to 5 MB.'
        : 'PDF or image, up to 5 MB.';
});

const startResubmit = (payment) => {
    resubmitting.value = payment;
    resubmitForm.reset();
    resubmitForm.clearErrors();
    resubmitForm.amount = payment.amount;
    resubmitForm.payment_method = payment.payment_method;
    resubmitForm.payment_date = payment.payment_date_input;
    resubmitForm.reference_number = payment.reference_number ?? '';
};

const closeResubmit = () => {
    resubmitting.value = null;
    resubmitForm.reset();
};

const submitResubmit = () =>
    resubmitForm.post(`/my/payments/${resubmitting.value.id}/resubmit`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: closeResubmit,
    });

const refunding = ref(null);
const refundConfirming = ref(null);

// Money is shown with thousand separators and two decimals wherever it
// appears — a fee is a currency amount, not a bare integer.
const money = (value) =>
    Number(value).toLocaleString('en-PH', {
        minimumFractionDigits: 2,
        maximumFractionDigits: 2,
    });

// A refund claim is a disbursement instruction, not just a complaint — MSD
// pays by bank transfer, so the payee block and the original receipt are as
// mandatory as the reason.
const refundForm = useForm({
    reason: '',
    account_name: '',
    bank_name: '',
    account_number: '',
    proof: null,
});

// Requesting a refund first surfaces the receipt-return notice. Only once the
// participant confirms it are they taken into the claim form.
const startRefund = (payment) => {
    refundConfirming.value = payment;
    refundForm.reset();
    refundForm.clearErrors();
};

const closeRefundConfirm = () => {
    refundConfirming.value = null;
};

const confirmRefund = () => {
    refunding.value = refundConfirming.value;
    refundConfirming.value = null;
};

const closeRefund = () => {
    refunding.value = null;
    refundForm.reset();
};

const submitRefund = () =>
    refundForm.post(`/my/payments/${refunding.value.id}/refund`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: closeRefund,
    });

// A physical copy of the official receipt: paid for with a GCash courier fee,
// proved with a screenshot, then prepared and shipped by CSC. Optional for
// everyone — this is the ask, the payment details, and the proof in one modal.
const requestingOr = ref(null);
const orForm = useForm({
    proof: null,
    notes: '',
});

const startPhysicalOr = (payment) => {
    requestingOr.value = payment;
    orForm.reset();
    orForm.clearErrors();
};

const closePhysicalOr = () => {
    requestingOr.value = null;
    orForm.reset();
};

const submitPhysicalOr = () =>
    orForm.post(`/my/payments/${requestingOr.value.id}/physical-or`, {
        forceFormData: true,
        preserveScroll: true,
        onSuccess: closePhysicalOr,
    });
</script>

<template>
    <Head title="Payments" />

    <AuthenticatedLayout title="Payments" current="payments">
        <div class="mx-auto max-w-7xl space-y-5">
            <!--
                Two abreast on a phone and three once there is a row for them.
                "Awaiting review" is amber only when there is something in it —
                a standing amber tile reading nought teaches the reader to stop
                looking at the row.
            -->
            <div
                v-if="awaitingPayment.length || payments.length"
                class="grid grid-cols-2 gap-3 sm:grid-cols-3"
            >
                <AppStatTile
                    label="Owed"
                    :value="'₱' + money(owed)"
                    icon="card"
                    :tone="owed > 0 ? 'warning' : 'brand'"
                    :caption="
                        awaitingPayment.length
                            ? `Across ${awaitingPayment.length} training${awaitingPayment.length === 1 ? '' : 's'}`
                            : 'Nothing outstanding'
                    "
                />
                <AppStatTile
                    label="Awaiting Review"
                    :value="'₱' + money(underReview)"
                    icon="clock"
                    caption="Submitted, not yet verified"
                />
                <!--
                    Green only when there is something to be pleased about.
                    A settled total is good news; a settled total of nought is
                    just a participant who has not paid anything yet, and
                    painting that green says the opposite of what the amber
                    "Owed" tile beside it is saying about the same person.
                -->
                <AppStatTile
                    label="Paid"
                    :value="'₱' + money(verified)"
                    icon="check-circle"
                    :tone="verified > 0 ? 'success' : 'brand'"
                    caption="Confirmed by CSC"
                    class="col-span-2 sm:col-span-1"
                />
            </div>

            <AppHelpLink anchor="payments">How paying a training fee works</AppHelpLink>

            <!-- Owed -->
            <div
                v-if="awaitingPayment.length"
                class="grid items-start gap-5"
                :class="payment_settings ? 'lg:grid-cols-[minmax(0,1fr)_19rem]' : ''"
            >
                <!--
                    Where the money goes, laid out like the deposit slip it gets
                    copied onto. First on a phone, because nobody can pay before
                    reading it. The account is an admin-editable setting, so it
                    is rendered, never hard-coded.
                -->
                <section
                    v-if="payment_settings"
                    class="rounded-xl bg-csc-blue p-5 text-white shadow-md sm:p-6 lg:sticky lg:top-20 lg:order-last"
                >
                    <h2 class="text-base font-semibold tracking-tight sm:text-lg">Deposit to</h2>
                    <p
                        v-if="payment_settings.instructions"
                        class="mt-2 border-b border-dashed border-white/40 pb-4 text-sm leading-relaxed text-white/85"
                    >
                        {{ payment_settings.instructions }}
                    </p>
                    <dl class="mt-4 space-y-3 text-sm">
                        <div>
                            <dt class="text-xs text-white/75">Account no.</dt>
                            <!-- One tap selects the whole number, ready to copy. -->
                            <dd class="mt-0.5 font-mono text-xl font-semibold tracking-wide break-all select-all">
                                {{ payment_settings.account_number }}
                            </dd>
                        </div>
                        <div>
                            <dt class="text-xs text-white/75">Account name</dt>
                            <dd class="mt-0.5 font-medium">{{ payment_settings.account_name }}</dd>
                        </div>
                        <div>
                            <dt class="text-xs text-white/75">Bank</dt>
                            <dd class="mt-0.5 font-medium">{{ payment_settings.bank_name }}</dd>
                        </div>
                    </dl>
                </section>

                <AppCard title="Awaiting Payment">
                    <p class="mb-5 border-b border-csc-line pb-4 text-sm leading-relaxed text-csc-ink-muted">
                        Paying in person? Go to <strong class="font-semibold text-csc-ink">{{ pay_at }}</strong
                        >. Other field offices cannot record your payment.
                    </p>
                    <ul class="divide-y divide-csc-line">
                        <li
                            v-for="item in awaitingPayment"
                            :key="item.registration_id"
                            class="py-5 first:pt-0 last:pb-0"
                        >
                            <div class="flex flex-wrap items-start gap-4">
                                <AppDateTile
                                    :day="item.training.starts_at.split(' ')[0]"
                                    :month="item.training.starts_at.split(' ')[1]"
                                />
                                <div class="min-w-0 flex-1 basis-48">
                                    <p class="font-semibold text-csc-ink">{{ item.training.title }}</p>
                                    <p class="mt-0.5 text-sm text-csc-ink-subtle">
                                        {{ formatDateRange(item.training.starts_at, item.training.ends_at) }}
                                    </p>
                                    <p v-if="item.training.mode_label" class="text-sm text-csc-ink-subtle">
                                        {{ item.training.mode_label }}
                                    </p>
                                    <template v-if="item.on_note">
                                        <AppBadge class="mt-2" status="pending" label="Promissory Note, fee still due" />
                                        <p class="mt-1.5 text-sm text-csc-ink-muted">
                                            Your slot is secured. Your certificate is held until this fee is paid.
                                        </p>
                                    </template>
                                </div>
                                <div
                                    class="flex w-full items-center justify-between gap-3 sm:w-auto sm:flex-col sm:items-end"
                                >
                                    <p class="text-xl font-bold text-csc-blue">₱{{ money(item.amount) }}</p>
                                    <AppButton
                                        v-if="paying?.registration_id !== item.registration_id"
                                        size="sm"
                                        icon="plus"
                                        @click="startPaying(item)"
                                    >
                                        Record Payment
                                    </AppButton>
                                </div>
                            </div>

                            <form
                                v-if="paying?.registration_id === item.registration_id"
                                class="mt-5 grid gap-5 border-t border-csc-line pt-5"
                                novalidate
                                @submit.prevent="submit"
                            >
                                <!--
                                    The three answers, on one line. They fitted a
                                    two-column grid awkwardly while the reference
                                    number was among them; without it the row is
                                    exactly what a payment is — how much, how, and
                                    when.
                                -->
                                <div class="grid gap-5 sm:grid-cols-3">
                                    <AppInput
                                        v-model="form.amount"
                                        label="Amount Paid"
                                        type="number"
                                        :error="form.errors.amount"
                                        required
                                    />

                                    <AppSelect
                                        v-model="form.payment_method"
                                        label="Method"
                                        :options="availableMethods"
                                        :error="form.errors.payment_method"
                                        required
                                    />

                                    <AppInput
                                        v-model="form.payment_date"
                                        :label="isPromissory ? 'Date Signed' : 'Date Paid'"
                                        type="date"
                                        :error="form.errors.payment_date"
                                        required
                                    />
                                </div>

                                <AppAlert v-if="isPromissory" tone="info">
                                    A promissory note secures your slot and gives you access to the training,
                                    including the join link for online sessions. Your certificate is held until
                                    the fee is paid and verified.
                                </AppAlert>

                                <!--
                                    Emphasised on purpose, not folded into the file
                                    field's hint: the two most common reasons a
                                    verification stalls are a screenshot of a
                                    transfer that never actually went through, and
                                    a photo too blurry to read the amount or
                                    reference number against. Scoped to an actual
                                    online transfer — the wording does not fit a
                                    counter receipt or an already-issued OR.
                                -->
                                <AppAlert v-else-if="isOnlineTransfer" tone="warning" title="Before you upload">
                                    <ul class="list-disc space-y-1.5 pl-4">
                                        <li>
                                            Open your screenshot or receipt and check that it clearly shows
                                            <strong>“TRANSFER SUCCESSFUL”</strong> (or your bank/e-wallet’s own
                                            success message). A pending, failed, or cancelled transaction cannot
                                            be verified.
                                        </li>
                                        <li>
                                            Make sure the amount, date, and reference number are sharp and
                                            easy to read — not cropped out, covered, or blurry.
                                        </li>
                                    </ul>
                                </AppAlert>

                                <!--
                                    Filing a fee already paid at a counter that
                                    never made it into a registration here — the
                                    gap this method exists for. Says so up front so
                                    it is not chosen by mistake for an ordinary
                                    counter payment the field office already has on
                                    record.
                                -->
                                <AppAlert v-else-if="isOfficialReceipt" tone="info" title="Already paid, not yet reflected">
                                    Use this only if you already paid in person — for example at your field
                                    office — and hold a physical Official Receipt, but the payment is not
                                    showing up here. Enter the OR number exactly as printed and attach a clear
                                    photo of the receipt; CSC staff will verify it directly with the field
                                    office.
                                </AppAlert>

                                <AppInput
                                    v-if="isOfficialReceipt"
                                    v-model="form.reference_number"
                                    label="Official Receipt (OR) Number"
                                    hint="Exactly as printed on the receipt."
                                    :error="form.errors.reference_number"
                                    required
                                />

                                <AppFileField
                                    id="proof"
                                    :label="proofLabel"
                                    accept=".pdf,.jpg,.jpeg,.png"
                                    :hint="proofHint"
                                    :preview-hint="proofPreviewHint"
                                    :required="proofRequired"
                                    :error="form.errors.proof"
                                    :progress="form.progress"
                                    @change="form.proof = $event"
                                />

                                <div class="flex flex-wrap justify-end gap-3">
                                    <AppButton variant="ghost" type="button" @click="paying = null">
                                        Cancel
                                    </AppButton>
                                    <AppButton type="submit" :loading="form.processing" icon="check">Submit</AppButton>
                                </div>
                            </form>
                        </li>
                    </ul>
                </AppCard>
            </div>

            <!-- History -->
            <AppCard title="My Payments" :padded="payments.length > 0">
                <AppEmptyState
                    v-if="!payments.length"
                    title="No payments recorded"
                    description="Payments you submit appear here with their verification status."
                    icon="card"
                />

                <ul v-else class="divide-y divide-csc-line">
                    <li v-for="payment in payments" :key="payment.id" class="py-5 first:pt-0 last:pb-0">
                        <div class="flex flex-wrap items-start gap-4">
                            <AppDateTile
                                v-if="payment.training.starts_at"
                                :day="payment.training.starts_at.split(' ')[0]"
                                :month="payment.training.starts_at.split(' ')[1]"
                            />
                            <div class="min-w-0 flex-1 basis-48">
                                <!--
                                    A Link, not an anchor. This is an in-app
                                    route, and a plain <a> tears the SPA down
                                    and rebuilds it — a full reload to move one
                                    page sideways.
                                -->
                                <p class="font-semibold text-csc-ink">
                                    <Link
                                        :href="payment.training.url"
                                        class="rounded hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                                    >
                                        {{ payment.training.title }}
                                    </Link>
                                </p>
                                <p v-if="payment.training.starts_at" class="mt-0.5 text-sm text-csc-ink-subtle">
                                    {{ formatDateRange(payment.training.starts_at, payment.training.ends_at) }}
                                    <template v-if="payment.training.mode_label">
                                        · {{ payment.training.mode_label }}
                                    </template>
                                </p>
                                <p class="mt-2 text-sm text-csc-ink-muted">
                                    <template v-if="payment.is_note">Signed on {{ payment.payment_date }}</template>
                                    <template v-else>Paid by {{ payment.method }} on {{ payment.payment_date }}</template>
                                </p>
                                <p v-if="payment.reference_number" class="text-sm text-csc-ink-subtle">
                                    Ref {{ payment.reference_number }}
                                </p>
                            </div>
                            <div class="flex w-full items-center justify-between gap-2 sm:w-auto sm:flex-col sm:items-end">
                                <p class="text-xl font-bold text-csc-blue">₱{{ money(payment.amount) }}</p>
                                <AppBadge :status="payment.is_note ? 'pending' : payment.status" :label="payment.status_label" />
                            </div>
                        </div>

                        <p
                            v-if="payment.rejection_reason"
                            class="mt-4 rounded-lg bg-danger-soft px-3 py-2.5 text-sm text-danger"
                        >
                            {{ payment.rejection_reason }}
                        </p>

                        <!--
                            A real button, not a row action: this is the one
                            thing standing between the participant and a
                            payment stuck at a rejection, so it needs to read
                            as obviously clickable rather than sit at the same
                            weight as "View proof" in the row below.
                        -->
                        <AppButton
                            v-if="payment.can_resubmit"
                            class="mt-3"
                            size="sm"
                            icon="pencil"
                            @click="startResubmit(payment)"
                        >
                            Correct and resubmit
                        </AppButton>

                        <AppButton
                            v-if="payment.can_request_refund"
                            class="mt-3"
                            size="sm"
                            icon="arrow-left"
                            @click="startRefund(payment)"
                        >
                            Request refund
                        </AppButton>

                        <div v-if="paymentActions(payment).length" class="mt-4">
                            <AppRowActions :actions="paymentActions(payment)" layout="card" />
                        </div>

                        <!-- A claim in flight: where it is, and how far along. -->
                        <div
                            v-if="payment.refund"
                            class="mt-4 rounded-lg border border-csc-line bg-csc-blue-tint/40 p-4"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-sm font-medium text-csc-ink">
                                    Refund {{ payment.refund.request_code }}
                                    <span class="text-csc-ink-subtle">· ₱{{ money(payment.refund.amount) }}</span>
                                </p>
                                <AppBadge :status="payment.refund.status" />
                            </div>

                            <p class="mt-1.5 text-sm text-csc-ink-muted">{{ payment.refund.message }}</p>

                            <p
                                v-if="payment.refund.rejection_reason"
                                class="mt-1.5 text-sm text-danger"
                            >
                                {{ payment.refund.rejection_reason }}
                            </p>

                            <AppStageTrack
                                v-if="payment.refund.stages.length"
                                :stages="payment.refund.stages"
                                aria-label="Refund progress"
                                class="mt-4"
                            />
                        </div>

                        <!-- A physical OR request in flight, rendered the same
                             way as a refund claim: where it is, and how far
                             along the delivery pipeline that is. -->
                        <div
                            v-if="payment.physical_or"
                            class="mt-4 rounded-lg border border-csc-line bg-csc-blue-tint/40 p-4"
                        >
                            <div class="flex flex-wrap items-center justify-between gap-2">
                                <p class="text-sm font-medium text-csc-ink">
                                    Physical OR {{ payment.physical_or.request_code }}
                                    <span v-if="payment.physical_or.courier_name" class="text-csc-ink-subtle">
                                        · {{ payment.physical_or.courier_name }}
                                        <template v-if="payment.physical_or.tracking_number">
                                            {{ payment.physical_or.tracking_number }}
                                        </template>
                                    </span>
                                </p>
                                <AppBadge :status="payment.physical_or.status" />
                            </div>

                            <p class="mt-1.5 text-sm text-csc-ink-muted">{{ payment.physical_or.message }}</p>

                            <p
                                v-if="payment.physical_or.rejection_reason"
                                class="mt-1.5 text-sm text-danger"
                            >
                                {{ payment.physical_or.rejection_reason }}
                            </p>

                            <AppStageTrack
                                v-if="payment.physical_or.stages.length"
                                :stages="payment.physical_or.stages"
                                aria-label="Physical receipt progress"
                                class="mt-4"
                            />

                            <Link
                                v-if="payment.physical_or.can_upload_proof"
                                href="/my/physical-or"
                                class="mt-3 inline-block rounded text-xs font-semibold text-csc-blue underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                            >
                                Upload courier fee proof
                            </Link>
                        </div>
                    </li>
                </ul>
            </AppCard>
        </div>

        <!--
            Correcting a rejected payment: the same fields the first
            submission asked for, pre-filled, with the reason it came back
            shown above them so the correction actually addresses it.
        -->
        <AppModal
            :open="resubmitting !== null"
            title="Correct this payment"
            :subtitle="resubmitting ? `For “${resubmitting.training.title}”.` : undefined"
            size="lg"
            @close="closeResubmit"
        >
            <form class="space-y-4" @submit.prevent="submitResubmit">
                <AppAlert v-if="resubmitting?.rejection_reason" tone="danger" title="Why this was rejected">
                    {{ resubmitting.rejection_reason }}
                </AppAlert>

                <div class="grid gap-4 sm:grid-cols-3">
                    <AppInput
                        v-model="resubmitForm.amount"
                        label="Amount Paid"
                        type="number"
                        :error="resubmitForm.errors.amount"
                        required
                    />

                    <AppSelect
                        v-model="resubmitForm.payment_method"
                        label="Method"
                        :options="resubmitAvailableMethods"
                        :error="resubmitForm.errors.payment_method"
                        required
                    />

                    <AppInput
                        v-model="resubmitForm.payment_date"
                        :label="resubmitIsPromissory ? 'Date Signed' : 'Date Paid'"
                        type="date"
                        :error="resubmitForm.errors.payment_date"
                        required
                    />
                </div>

                <AppInput
                    v-if="resubmitIsOfficialReceipt"
                    v-model="resubmitForm.reference_number"
                    label="Official Receipt (OR) Number"
                    hint="Exactly as printed on the receipt."
                    :error="resubmitForm.errors.reference_number"
                    required
                />

                <AppFileField
                    id="resubmit-proof"
                    :label="resubmitProofLabel"
                    accept=".pdf,.jpg,.jpeg,.png"
                    :hint="resubmitProofHint"
                    :required="resubmitProofRequired"
                    :error="resubmitForm.errors.proof"
                    :progress="resubmitForm.progress"
                    @change="resubmitForm.proof = $event"
                />

                <p v-if="resubmitting?.proof_url" class="text-xs text-csc-ink-subtle">
                    <a
                        :href="resubmitting.proof_url"
                        target="_blank"
                        rel="noopener"
                        class="rounded text-csc-blue underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue"
                    >View the file currently on record</a>
                </p>

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="closeResubmit">Cancel</AppButton>
                    <AppButton type="submit" icon="check" :loading="resubmitForm.processing">
                        Resubmit for verification
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <AppModal
            :open="refunding !== null"
            title="Request a refund"
            :subtitle="
                refunding
                    ? `₱${money(refunding.amount)} for “${refunding.training.title}”. CSC reviews the claim, then Management Services releases the transfer.`
                    : undefined
            "
            @close="closeRefund"
        >
            <form class="space-y-4" @submit.prevent="submitRefund">
                <AppTextarea
                    v-model="refundForm.reason"
                    label="Why are you requesting a refund?"
                    hint="At least 10 characters, so finance can act on it without coming back to you."
                    :error="refundForm.errors.reason"
                    required
                />

                <fieldset class="space-y-4 rounded-lg border border-csc-line p-4">
                    <legend class="px-1.5 text-sm font-medium text-csc-ink">
                        Where should the refund be sent?
                    </legend>

                    <AppInput
                        v-model="refundForm.account_name"
                        label="Account name"
                        hint="Exactly as it appears on the account — a mismatch will bounce the transfer."
                        :error="refundForm.errors.account_name"
                        required
                    />
                    <AppInput
                        v-model="refundForm.bank_name"
                        label="Bank"
                        :error="refundForm.errors.bank_name"
                        required
                    />
                    <AppInput
                        v-model="refundForm.account_number"
                        label="Account number"
                        :error="refundForm.errors.account_number"
                        required
                    />
                </fieldset>

                <AppFileField
                    id="refund-proof"
                    label="Proof of the original payment"
                    hint="Your CSC official receipt or deposit slip. PDF, JPG or PNG, up to 5 MB."
                    accept=".pdf,.jpg,.jpeg,.png"
                    required
                    :error="refundForm.errors.proof"
                    :progress="refundForm.progress"
                    @change="refundForm.proof = $event"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="closeRefund">Cancel</AppButton>
                    <AppButton type="submit" :loading="refundForm.processing">
                        Send request
                    </AppButton>
                </div>
            </form>
        </AppModal>

        <!--
            The receipt-return notice is its own step before the claim form: a
            refund is not processed without the original official receipt, so the
            participant is told that before they begin, not buried inside it.
        -->
        <AppModal
            :open="refundConfirming !== null"
            title="Return your official receipt"
            :subtitle="
                refundConfirming
                    ? `₱${money(refundConfirming.amount)} for “${refundConfirming.training.title}”.`
                    : undefined
            "
            @close="closeRefundConfirm"
        >
            <AppAlert tone="info">
                The original official receipt(s) must be returned to {{ office.name }}
                or to the nearest CSC Field Office / Satellite Office — they are required as
                attachment for the processing of your refund.
            </AppAlert>

            <div class="mt-5 flex justify-end gap-2">
                <AppButton type="button" variant="ghost" @click="closeRefundConfirm">Cancel</AppButton>
                <AppButton type="button" icon="check" @click="confirmRefund">Continue</AppButton>
            </div>
        </AppModal>

        <!--
            The physical OR request: delivery instructions and the GCash details
            first, then the fee proof. Everything the participant sees here is
            editable by Admin/Super Admin on the admin queue.
        -->
        <AppModal
            :open="requestingOr !== null"
            title="Request a physical official receipt"
            :subtitle="
                requestingOr
                    ? `A hard copy of the OR for “${requestingOr.training.title}” will be shipped to you.`
                    : undefined
            "
            @close="closePhysicalOr"
        >
            <form class="space-y-4" @submit.prevent="submitPhysicalOr">
                <AppAlert tone="info">
                    {{ physical_or_settings?.instructions ?? 'To have your official receipt delivered, please pay the courier fee to the GCash account below, then upload a screenshot of your transaction.' }}
                </AppAlert>

                <div class="rounded-lg border border-csc-line bg-csc-mist/40 p-3 text-sm">
                    <p class="font-medium text-csc-ink">Payment details</p>
                    <dl class="mt-1.5 grid gap-y-1 text-csc-ink-muted">
                        <div class="flex gap-2">
                            <dt class="w-28 shrink-0 text-csc-ink-subtle">Courier fee</dt>
                            <dd class="font-semibold text-csc-ink">₱{{ money(physical_or_settings?.courier_fee ?? 200) }}</dd>
                        </div>
                        <div class="flex gap-2">
                            <dt class="w-28 shrink-0 text-csc-ink-subtle">GCash</dt>
                            <dd class="font-mono font-semibold text-csc-ink">{{ physical_or_settings?.gcash_number }}</dd>
                        </div>
                        <div class="flex gap-2">
                            <dt class="w-28 shrink-0 text-csc-ink-subtle">Account name</dt>
                            <dd class="text-csc-ink">{{ physical_or_settings?.account_name }}</dd>
                        </div>
                    </dl>
                </div>

                <AppFileField
                    id="physical-or-proof"
                    label="Screenshot of the GCash transaction"
                    hint="Proof of the courier fee payment. PDF, JPG or PNG, up to 5 MB."
                    accept=".pdf,.jpg,.jpeg,.png"
                    :error="orForm.errors.proof"
                    :progress="orForm.progress"
                    @change="orForm.proof = $event"
                />

                <AppTextarea
                    v-model="orForm.notes"
                    label="Delivery notes"
                    hint="Optional — anything the courier should know."
                    :error="orForm.errors.notes"
                />

                <div class="flex justify-end gap-2">
                    <AppButton type="button" variant="ghost" @click="closePhysicalOr">Cancel</AppButton>
                    <AppButton type="submit" icon="check" :loading="orForm.processing">
                        Submit request
                    </AppButton>
                </div>
            </form>
        </AppModal>
    </AuthenticatedLayout>
</template>
