<script setup>
import { computed } from 'vue';

/**
 * One participant's fee on the roster, and the one button that changes it. The
 * status itself is the badge the roster draws above this.
 *
 * This is OTRS's proof-of-payment screen folded into the roster: the Field
 * Office opens a training, sees its own participants, looks at each proof and
 * decides on the row. As in OTRS there is a single Update status button; the
 * roster offers the statuses this row can move to.
 *
 * Shared by both roster layouts, the same as RosterActions — `row` for the
 * table cell, `card` for the phone — so the two cannot offer different things.
 * It is told what the viewer may do; it does not decide.
 */
const props = defineProps({
    registration: { type: Object, required: true },
    layout: {
        type: String,
        default: 'row',
        validator: (value) => ['row', 'card'].includes(value),
    },
    /** Whether this viewer handles payments (Field Office, HRD). */
    canAct: { type: Boolean, default: false },
    /** Whether there is any status this viewer may move the row to. */
    canUpdate: { type: Boolean, default: false },
});

defineEmits(['update', 'history']);

const payment = computed(() => props.registration.payment);
const peso = (value) =>
    Number(value).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const button =
    'inline-flex items-center rounded-md px-2.5 py-1 text-xs font-semibold transition-colors duration-150 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue';
const link =
    'rounded text-xs font-medium text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue';
</script>

<template>
    <div :class="layout === 'row' ? 'min-w-44 space-y-1.5' : 'space-y-2'">
        <!-- Paid: the receipt, which is what anyone asking is asking about. -->
        <p v-if="payment.state === 'paid'" class="text-xs text-csc-ink-muted">
            <span class="font-mono text-csc-ink">OR {{ payment.or_number ?? '—' }}</span>
            <template v-if="payment.or_date"> · {{ payment.or_date }}</template>
            <span class="block text-2xs text-csc-ink-subtle">{{ payment.method }}</span>
        </p>

        <p v-else-if="payment.state === 'promissory'" class="text-xs text-csc-ink-muted">
            Fee still owed. The certificate waits for the actual payment.
        </p>

        <!-- Waiting on this office: what was sent, and the proof to check it against. -->
        <template v-else-if="payment.state === 'for-verification' && payment.pending">
            <p class="text-xs text-csc-ink-muted">
                <span class="font-medium text-csc-ink">₱{{ peso(payment.pending.amount) }}</span>
                · {{ payment.pending.method }}
                <span class="block text-2xs text-csc-ink-subtle">
                    Paid {{ payment.pending.payment_date }}
                    <template v-if="payment.pending.reference_number">
                        · Ref {{ payment.pending.reference_number }}
                    </template>
                    · sent {{ payment.pending.submitted }}
                </span>
            </p>

            <a
                v-if="canAct && payment.pending.proof_url"
                :href="payment.pending.proof_url"
                target="_blank"
                rel="noopener"
                :class="link"
            >
                View proof
            </a>
        </template>

        <!-- Returned: the reason the participant was given, so the office can answer the phone. -->
        <p v-if="payment.state === 'unpaid' && payment.returned_reason" class="max-w-56 text-xs text-danger">
            Returned: {{ payment.returned_reason }}
        </p>

        <div v-if="canUpdate || (canAct && payment.has_history)" class="flex flex-wrap items-center gap-x-3 gap-y-1.5">
            <button
                v-if="canUpdate"
                type="button"
                :class="[button, 'bg-csc-blue text-white hover:bg-csc-blue-deep']"
                :aria-label="`Update status of ${registration.name}`"
                @click="$emit('update', registration)"
            >
                Update status
            </button>
            <button
                v-if="canAct && payment.has_history"
                type="button"
                :class="[link, 'text-csc-ink-subtle']"
                @click="$emit('history', registration)"
            >
                History
            </button>
        </div>
    </div>
</template>
