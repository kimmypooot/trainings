<script setup>
import { computed } from 'vue';

/**
 * Status pill. Always renders an icon alongside the label — status is never
 * carried by colour alone, so it survives colour blindness and greyscale print.
 */
const props = defineProps({
    status: {
        type: String,
        default: 'neutral',
        validator: (value) =>
            [
                'neutral',
                'pending',
                'approved',
                'waitlisted',
                'rejected',
                'completed',
                'cancelled',
                'processing',
                'verified',
                'voided',
                // The refund pipeline. It gets its own entries rather than
                // being mapped onto pending/approved because the stage name is
                // the whole point of the badge on that screen.
                'for_review',
                'forwarded_to_msd',
                'for_release',
                'refunded',
                // The agency-request correspondence.
                'under_review',
                'requirements_sent',
                'confirmed',
                // The physical-OR delivery pipeline. Same reasoning as the
                // refund stages: the in-flight ones share the warning treatment
                // because they are all "still waiting".
                'request_submitted',
                'payment_verification_pending',
                'payment_verified',
                'preparing',
                'ready_for_shipment',
                'shipped',
                'delivered',
                // The supervisory-course supporting document. The classification
                // of the training itself, and the stages of its proof.
                'supervisory',
                'practice',
                'document_required',
                'document_submitted',
                'document_verified',
                'document_rejected',
                // A participant's fee on the roster, in the words the Field
                // Office used in OTRS. See RosterFilter::PAYMENT_STATES.
                'payment_unpaid',
                'payment_for_verification',
                'payment_paid',
                'payment_promissory',
                'payment_not_required',
            ].includes(value),
    },
    label: { type: String, default: null },
});

const variants = {
    neutral: { classes: 'bg-csc-blue-tint text-csc-ink', icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 8v4m0 4h.01', label: 'Unknown' },
    pending: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'Pending',
    },
    approved: {
        classes: 'bg-info-soft text-info',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM8.5 12.5l2.5 2.5 4.5-5',
        label: 'Approved',
    },
    rejected: {
        classes: 'bg-danger-soft text-danger',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM9 9l6 6M15 9l-6 6',
        label: 'Rejected',
    },
    completed: {
        classes: 'bg-success-soft text-success',
        icon: 'M5 12.5l4.5 4.5L19 7.5',
        label: 'Completed',
    },
    cancelled: {
        classes: 'bg-danger-soft text-danger',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM9 9l6 6M15 9l-6 6',
        label: 'Cancelled',
    },
    waitlisted: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'Waitlisted',
    },
    processing: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'Processing',
    },
    verified: {
        classes: 'bg-success-soft text-success',
        icon: 'M5 12.5l4.5 4.5L19 7.5',
        label: 'Verified',
    },
    voided: {
        classes: 'bg-csc-mist text-csc-ink-muted',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM5.6 5.6l12.8 12.8',
        label: 'Voided',
    },
    // Refund stages. The three in-flight ones share the warning treatment —
    // they are all "still waiting", and distinguishing them by colour would
    // imply a severity difference that is not there. The label carries the
    // detail, which is the rule everywhere else in this map too.
    for_review: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'For Review',
    },
    forwarded_to_msd: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M5 12h12m-4-4l4 4-4 4',
        label: 'Forwarded to MSD',
    },
    for_release: {
        classes: 'bg-info-soft text-info',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM8.5 12.5l2.5 2.5 4.5-5',
        label: 'For Release',
    },
    refunded: {
        classes: 'bg-success-soft text-success',
        icon: 'M5 12.5l4.5 4.5L19 7.5',
        label: 'Refunded',
    },
    // Agency-request stages. Same reasoning as the refund pipeline: the ones
    // still in flight share the warning treatment because they are all "still
    // waiting", and the label carries which kind of waiting it is.
    under_review: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'Under HRD Review',
    },
    requirements_sent: {
        classes: 'bg-info-soft text-info',
        icon: 'M5 12h12m-4-4l4 4-4 4',
        label: 'Requirements Sent',
    },
    confirmed: {
        classes: 'bg-info-soft text-info',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM8.5 12.5l2.5 2.5 4.5-5',
        label: 'Confirmed',
    },
    // Physical-OR delivery stages. The long middle is all "still in flight",
    // so those share the warning treatment; once money is verified the
    // treatment turns informational, and the two terminal happy endings are
    // success. The label carries the detail, which is the rule everywhere in
    // this map too.
    request_submitted: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'Request Submitted',
    },
    payment_verification_pending: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'Payment Verification Pending',
    },
    payment_verified: {
        classes: 'bg-info-soft text-info',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM8.5 12.5l2.5 2.5 4.5-5',
        label: 'Payment Verified',
    },
    preparing: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'Preparing Physical OR',
    },
    ready_for_shipment: {
        classes: 'bg-info-soft text-info',
        icon: 'M5 12h12m-4-4l4 4-4 4',
        label: 'Ready for Shipment',
    },
    shipped: {
        classes: 'bg-info-soft text-info',
        icon: 'M5 12h12m-4-4l4 4-4 4',
        label: 'Shipped',
    },
    delivered: {
        classes: 'bg-success-soft text-success',
        icon: 'M5 12.5l4.5 4.5L19 7.5',
        label: 'Delivered',
    },
    // The supervisory-course classification, and the lifecycle of its proof.
    // The classification is a fact about the training, not a status, so it
    // wears the brand tint rather than a semantic colour. The document stages
    // map onto the same in-flight/happy/terminal treatment as every other
    // workflow in this map.
    supervisory: {
        classes: 'bg-csc-blue-tint text-csc-blue',
        icon: 'M12 3l2.5 5.5 6 .5-4.5 4 1.5 6-5.5-3-5.5 3 1.5-6-4.5-4 6-.5z',
        label: 'Supervisory Development',
    },
    /*
     * A rehearsal scanning station: reaches real verdicts against a real roster
     * and writes nothing.
     *
     * Warning treatment rather than the brand tint `supervisory` wears, even
     * though both are facts rather than workflow stages. The distinction is
     * what happens if the reader misses it: mistaking a supervisory course for
     * an ordinary one costs nothing on that screen, while mistaking a practice
     * door for a live one means a day of attendance that was never recorded.
     */
    practice: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M9 3h6M10 3v6l-5 9a2 2 0 001.7 3h10.6a2 2 0 001.7-3l-5-9V3',
        label: 'Practice',
    },
    document_required: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M9 3h6v6h6v9a3 3 0 01-3 3H9a3 3 0 01-3-3V6a3 3 0 013-3z',
        label: 'Document Required',
    },
    document_submitted: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'Submitted – For Verification',
    },
    document_verified: {
        classes: 'bg-success-soft text-success',
        icon: 'M5 12.5l4.5 4.5L19 7.5',
        label: 'Verified',
    },
    document_rejected: {
        classes: 'bg-danger-soft text-danger',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM9 9l6 6M15 9l-6 6',
        label: 'Rejected',
    },
    // Pending (no payment yet) is the chase list, so it wears the attention tone; it is not an
    // error, which is why it is amber rather than red.
    payment_unpaid: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 8v4m0 4h.01',
        label: 'Pending',
    },
    payment_for_verification: {
        classes: 'bg-info-soft text-info',
        icon: 'M12 3a9 9 0 1 1 0 18 9 9 0 0 1 0-18ZM12 7v5l3 2',
        label: 'For Verification',
    },
    payment_paid: {
        classes: 'bg-success-soft text-success',
        icon: 'M5 12.5l4.5 4.5L19 7.5',
        label: 'Paid',
    },
    payment_promissory: {
        classes: 'bg-warning-soft text-warning',
        icon: 'M9 3h6v6h6v9a3 3 0 01-3 3H9a3 3 0 01-3-3V6a3 3 0 013-3z',
        label: 'Promissory Note',
    },
    payment_not_required: {
        classes: 'bg-csc-blue-tint text-csc-ink-muted',
        icon: 'M5 12h14',
        label: 'Free',
    },
};

const variant = computed(() => variants[props.status] ?? variants.neutral);
</script>

<template>
    <span
        class="inline-flex items-center gap-1.5 rounded-full px-2.5 py-1 text-xs font-semibold"
        :class="variant.classes"
    >
        <svg
            class="size-3.5 shrink-0"
            viewBox="0 0 24 24"
            fill="none"
            stroke="currentColor"
            stroke-width="2.2"
            aria-hidden="true"
        >
            <path :d="variant.icon" stroke-linecap="round" stroke-linejoin="round" />
        </svg>
        {{ label ?? variant.label }}
    </span>
</template>
