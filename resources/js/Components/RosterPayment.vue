<script setup>
import { computed } from 'vue';
import AppBadge from '@/Components/AppBadge.vue';

/**
 * One participant's fee on the roster, and what can be done about it.
 *
 * This is OTRS's proof-of-payment screen folded into the roster: the Field
 * Office opens a training, sees its own participants, looks at each proof and
 * decides on the row. The decisions post to the same review endpoint the
 * payments queue uses, so this is a second door onto one action rather than a
 * second definition of it.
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
    /** Whether a counter payment may be entered against this row. */
    canRecord: { type: Boolean, default: false },
    /** Whether an already accepted payment may be changed. */
    canOverride: { type: Boolean, default: false },
});

defineEmits(['mark-paid', 'return', 'record', 'override', 'history']);

const payment = computed(() => props.registration.payment);
const badge = computed(() => `payment_${payment.value.state.replace('-', '_')}`);

const peso = (value) =>
    Number(value).toLocaleString('en-PH', { minimumFractionDigits: 2, maximumFractionDigits: 2 });

const button =
    'inline-flex items-center rounded-md px-2.5 py-1 text-xs font-semibold transition-colors duration-150 focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue';
const link =
    'rounded text-xs font-medium text-csc-blue hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue';
</script>

<template>
    <div :class="layout === 'row' ? 'min-w-44 space-y-1.5' : 'space-y-2'">
        <AppBadge :status="badge" :label="payment.state_label" />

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

            <div v-if="canAct" class="flex flex-wrap items-center gap-1.5">
                <a
                    v-if="payment.pending.proof_url"
                    :href="payment.pending.proof_url"
                    target="_blank"
                    rel="noopener"
                    :class="[button, 'border border-csc-line bg-white text-csc-ink hover:border-csc-blue hover:text-csc-blue']"
                >
                    View proof
                </a>
                <button
                    type="button"
                    :class="[button, 'bg-success text-white hover:bg-success/90']"
                    @click="$emit('mark-paid', registration)"
                >
                    {{ payment.pending.is_promissory ? 'Accept note' : 'Mark as paid' }}
                </button>
                <button
                    type="button"
                    :class="[button, 'border border-danger/40 bg-white text-danger hover:bg-danger-soft']"
                    @click="$emit('return', registration)"
                >
                    Return
                </button>
            </div>
        </template>

        <!-- Returned: the reason the participant was given, so the office can answer the phone. -->
        <p v-if="payment.state === 'unpaid' && payment.returned_reason" class="max-w-56 text-xs text-danger">
            Returned: {{ payment.returned_reason }}
        </p>

        <div v-if="canAct && (canRecord || canOverride || payment.has_history)" class="flex flex-wrap items-center gap-x-3 gap-y-1">
            <button
                v-if="canRecord"
                type="button"
                :class="link"
                @click="$emit('record', registration)"
            >
                Record payment
            </button>
            <button
                v-if="canOverride"
                type="button"
                :class="link"
                @click="$emit('override', registration)"
            >
                Change status
            </button>
            <button
                v-if="payment.has_history"
                type="button"
                :class="[link, 'text-csc-ink-subtle']"
                @click="$emit('history', registration)"
            >
                History
            </button>
        </div>
    </div>
</template>
