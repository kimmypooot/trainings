<script setup>
import AppButton from '@/Components/AppButton.vue';

/**
 * Everything you can *do* to one registration from the roster.
 *
 * This exists because the roster renders its participants twice — a table on a
 * wide screen, stacked cards on a narrow one — and the two had drifted. The
 * table offered Record Payment, Cancel, the OR number and the "payment
 * awaiting review" note; the cards offered none of them. So a collecting
 * officer standing at a venue with a phone could not take a payment, and
 * nobody on a phone could cancel a registration or see that one had been paid.
 * Not a styling difference — a different set of things the roster could do,
 * depending on the width of the window it was open in.
 *
 * One component now answers "what can be done here", and the two layouts are a
 * presentational choice on top of that answer. A new action added here appears
 * in both, which is the only arrangement in which they cannot drift again.
 *
 * The predicates stay on the page rather than moving in here: whether a payment
 * may be recorded folds in whether the viewer handles payments and the
 * training's own fee settings, which is page knowledge. This component is told,
 * it does not decide.
 */
defineProps({
    registration: { type: Object, required: true },
    /*
     * `row` is a table cell: the main decision as a button with the lesser
     * ones under it, so the column stays narrow enough to be on screen — in
     * one line they ran past the table's edge. `card` is the mobile block, a
     * wrapping row.
     */
    layout: {
        type: String,
        default: 'row',
        validator: (value) => ['row', 'card'].includes(value),
    },
    /*
     * Whether this viewer may make the roster *decisions* — approve, waitlist,
     * reject, complete, issue a certificate. Those five all post to HRD-only
     * routes (`admin|superadmin`), so for a field-office or management reader
     * the buttons were a 403 with a click on it: the roster invited a field
     * office to issue a certificate the Commission's HRD alone issues.
     *
     * Payment actions are not here at all — see RosterPayment, which a Field
     * Office uses on rows whose decisions are not theirs. Defaults closed —
     * a viewer nobody vouched for gets the read-only rendering.
     */
    canManage: { type: Boolean, default: false },
    /** Whether this registration is still in a state that can be given up. */
    cancellable: { type: Boolean, default: false },
});

defineEmits(['decide', 'complete', 'issue', 'cancel']);

const offersOtherFormats = (registration, canManage) =>
    canManage &&
    Boolean(registration.certificate_number || !registration.fee_cleared) &&
    Boolean(registration.issuable_certificates?.length);

const link =
    'rounded py-1 text-xs font-semibold hover:underline focus-visible:outline-2 focus-visible:outline-offset-2 focus-visible:outline-csc-blue';
</script>

<template>
    <div
        :class="
            layout === 'row'
                ? 'flex flex-col items-end gap-1'
                : 'flex flex-wrap items-center justify-end gap-x-4 gap-y-2'
        "
    >
        <!-- An unpaid slot is decided by its status (RosterPayment): settling the fee approves it. -->
        <AppButton
            v-if="canManage && registration.status === 'pending' && registration.payment?.settled"
            size="sm"
            @click="$emit('decide', registration, 'approved')"
        >
            Approve
        </AppButton>

        <AppButton
            v-else-if="canManage && registration.status === 'approved'"
            size="sm"
            variant="ghost"
            @click="$emit('complete', registration)"
        >
            {{ registration.can_complete ? 'Mark Complete' : 'Complete (Override)' }}
        </AppButton>

        <template v-else-if="registration.status === 'completed'">
            <!--
                A promissory note gets someone into the room but not onto a
                certificate, so the button is replaced by the reason rather
                than left to fail.
            -->
            <span
                v-if="canManage && !registration.certificate_number && !registration.fee_cleared"
                class="text-2xs text-warning"
            >
                Fee outstanding
            </span>
            <AppButton
                v-else-if="canManage && !registration.certificate_number"
                size="sm"
                variant="ghost"
                @click="$emit('issue', registration)"
            >
                Issue Certificate
            </AppButton>
            <!-- Once certificated, or with the fee still due, an Appearance (say) can still be issued. -->
            <button
                v-if="offersOtherFormats(registration, canManage)"
                type="button"
                :class="[link, 'text-csc-blue']"
                @click="$emit('issue', registration)"
            >
                Other formats
            </button>
            <!--
                Issued in every format, or not this reader's to issue: the cell
                says so rather than showing a button HRD has to press.
            -->
            <span
                v-else-if="registration.certificate_number || !canManage"
                class="text-xs text-csc-ink-subtle"
            >—</span>
        </template>

        <span v-else-if="!cancellable" class="text-xs text-csc-ink-subtle">—</span>

        <!--
            Payment used to live here too — Record Payment, the OR number and
            "awaiting review". It moved to RosterPayment, the roster's own
            payment column, when the Field Office's payment desk moved onto
            the roster; leaving a second copy here would put the same fact in
            two cells of one row.
        -->
        <div
            v-if="cancellable || (canManage && registration.status === 'pending' && registration.payment?.state === 'not-required')"
            class="flex flex-wrap items-center justify-end gap-x-3"
        >
            <template v-if="canManage && registration.status === 'pending' && registration.payment?.state === 'not-required'">
                <button type="button" :class="[link, 'text-warning']" @click="$emit('decide', registration, 'waitlisted')">
                    Waitlist
                </button>
                <button type="button" :class="[link, 'text-danger']" @click="$emit('decide', registration, 'rejected')">
                    Reject
                </button>
            </template>
            <button v-if="cancellable" type="button" :class="[link, 'text-danger']" @click="$emit('cancel', registration)">
                Cancel
            </button>
        </div>
    </div>
</template>
