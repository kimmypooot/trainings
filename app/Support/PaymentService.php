<?php

namespace App\Support;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Models\Payment;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Notifications\PaymentReviewed;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Verifying payments.
 *
 * Money decisions are the one place where "who did this and when" matters
 * most, so every transition records the officer and the timestamp, and a
 * rejection is required to carry a reason.
 *
 * Refunds used to live here too; they outgrew it and moved to RefundService.
 */
class PaymentService
{
    /**
     * The PRIME-HRM incentive, as a fraction of the course fee.
     *
     * A constant rather than a row in payment_settings alongside the bank
     * details: those are clerical and change when an account changes, while a
     * discount rate is policy. Changing it should take a deploy and a review,
     * not a form submission.
     */
    public const PRIME_HRM_RATE = 0.20;

    /**
     * What a PRIME-HRM participant pays for this training, and what CSC forgoes.
     *
     * The single place the arithmetic happens, so no caller can compute its own
     * and disagree. The net is derived by *subtraction* rather than by a second
     * multiplication, which is what makes `gross − discount = net` true by
     * construction instead of true by luck.
     *
     * No rounding rule: course fees are always round figures that divide by 5,
     * so 20% of one is exact to the centavo. Inventing a rounding policy for a
     * case that cannot arise would be inventing behaviour nobody can check.
     *
     * @return array{gross: float, discount: float, net: float}
     */
    public static function primeHrmBreakdown(Training $training): array
    {
        $gross = round((float) $training->payment_amount, 2);
        $discount = round($gross * self::PRIME_HRM_RATE, 2);

        return [
            'gross' => $gross,
            'discount' => $discount,
            'net' => round($gross - $discount, 2),
        ];
    }

    /**
     * Verify a payment, recording the official receipt it was issued against.
     *
     * The OR block is what finance reconciles on. It is optional here because
     * a promissory note is verified without one — there is no receipt until
     * the money actually arrives.
     *
     * @param  array{or_number?: ?string, or_date?: ?string}  $receipt
     */
    public static function verify(
        Payment $payment,
        User $officer,
        ?string $remarks = null,
        array $receipt = [],
        bool $primeHrmDiscount = false
    ): Payment {
        if ($primeHrmDiscount) {
            self::applyPrimeHrmDiscount($payment);
        }

        $payment = self::decide($payment, PaymentStatus::Verified, $officer, $remarks, $receipt);

        self::confirmSlotOnSettlement($payment, $officer);

        return $payment;
    }

    /**
     * A settled fee confirms the slot.
     *
     * The office's rule: once a field office or HRD has accepted the money —
     * or the promissory note standing in for it — the participant is on the
     * final roster, and nobody should have to approve them a second time. The
     * human decision is still there; it has just moved to the point where the
     * payment is verified, which is where a person actually looks at the case.
     *
     * Deliberately narrow:
     *
     * - Pending only. A waitlisted registration holds no slot, so approving it
     *   here would put the training over capacity; the office has to decide
     *   whether to make room. Rejected and cancelled are decisions someone
     *   made on purpose, and paying must not quietly reverse them — which
     *   matters because the participant's payment screen still lists those
     *   registrations as owing.
     * - Runs after the payment is committed, and never throws. The money is a
     *   fact once verified; a registration that cannot be approved leaves the
     *   payment standing and waits for a human, rather than failing the
     *   verification the officer just made.
     * - Free trainings have no payment to verify, so they are still approved
     *   by hand. That is not an oversight — there is nothing to settle.
     */
    private static function confirmSlotOnSettlement(Payment $payment, User $officer): void
    {
        $registration = $payment->loadMissing('registration')->registration;

        if ($registration?->status !== RegistrationStatus::Pending) {
            return;
        }

        RegistrationService::review(
            $registration,
            RegistrationStatus::Approved,
            $officer,
            'Approved automatically when the fee was settled.',
        );
    }

    /**
     * Record that an already-tendered payment was made under the discount.
     *
     * Unlike a counter payment, the amount here is a fact — the money has
     * already moved — so ticking the box does not change it. It records *why*
     * the payment is short of the full fee, and refuses when the two do not
     * reconcile: a participant who paid something other than the discounted
     * price has a discrepancy the officer needs to see, not a note to paper
     * over it with.
     */
    private static function applyPrimeHrmDiscount(Payment $payment): void
    {
        $payment->loadMissing('training');

        if (! $payment->registration->feeApplies()) {
            throw ValidationException::withMessages([
                'prime_hrm_discount' => 'This training has no fee, so there is nothing to discount.',
            ]);
        }

        $breakdown = self::primeHrmBreakdown($payment->training);

        if (round((float) $payment->amount, 2) !== $breakdown['net']) {
            throw ValidationException::withMessages([
                'prime_hrm_discount' => sprintf(
                    'A PRIME-HRM payment for this training should be PHP %s, but this one is for PHP %s. Resolve the difference before applying the discount.',
                    number_format($breakdown['net'], 2),
                    number_format((float) $payment->amount, 2),
                ),
            ]);
        }

        $payment->forceFill([
            'prime_hrm_discount' => true,
            'discount_amount' => $breakdown['discount'],
        ])->save();
    }

    public static function reject(Payment $payment, User $officer, string $reason): Payment
    {
        return self::decide($payment, PaymentStatus::Rejected, $officer, $reason);
    }

    /**
     * A participant submitting proof of payment (or a promissory note) online.
     *
     * Locked and guarded the same way RefundService and PhysicalOrRequestService
     * guard their own "one open claim at a time" rule: without it, a double
     * form submission (double-click, slow response resubmitted, two tabs)
     * lands two pending payments on the same registration, and nothing stops
     * a collecting officer from verifying both — double-counting the fee in
     * RevenueService's sum and satisfying hasClearedFee() twice over for no
     * reason.
     *
     * @param  array{amount: mixed, payment_method: string, payment_date: mixed,
     *               reference_number?: ?string, proof_path?: ?string}  $data
     */
    public static function submit(Registration $registration, array $data): Payment
    {
        return DB::transaction(function () use ($registration, $data) {
            $locked = Registration::whereKey($registration->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $locked->loadMissing(['training', 'payments']);

            // hasClearedFee(), not hasSettledFee(): a verified promissory note
            // must still be payable online, the same way recordAtCounter()
            // lets staff clear one at the counter. Only an actually-cleared
            // fee is a reason to refuse a second payment.
            if ($locked->hasClearedFee()) {
                throw ValidationException::withMessages([
                    'payment' => 'This registration has already been paid.',
                ]);
            }

            $hasPending = $locked->payments->contains(
                fn (Payment $payment) => $payment->status === PaymentStatus::Pending
            );

            if ($hasPending) {
                throw ValidationException::withMessages([
                    'payment' => 'You already have a payment awaiting verification for this registration.',
                ]);
            }

            $payment = Payment::create([
                'registration_id' => $locked->getKey(),
                'user_id' => $locked->user_id,
                'training_id' => $locked->training_id,
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'payment_date' => $data['payment_date'],
                'proof_path' => $data['proof_path'] ?? null,
            ]);

            // The first entry in the payment's history. Every later step —
            // paid, returned, resubmitted — was already logged; the
            // submission was not, so the roster's history began mid-story.
            ActivityLogger::record(
                'payment.submitted',
                $payment,
                'Proof of payment submitted for verification.',
                ['amount' => (float) $payment->amount, 'method' => $payment->payment_method->value],
                $locked->user,
            );

            return $payment;
        });
    }

    /**
     * One payment covering several participants — an agency settling a group
     * with one LDDAP, or one official receipt for a delegation.
     *
     * OTRS handled this by typing the same OR on each row in turn. Each
     * participant still gets their own payment, through recordAtCounter(),
     * so the receipt, the audit entry, the notification and the slot
     * confirmation are exactly what a single counter payment produces; this
     * only saves entering the same receipt ten times.
     *
     * Deliberately not one transaction. Each recording is its own, with its
     * own lock, and one participant who turns out to be already paid is
     * reported and skipped rather than undoing the nine beside them — the
     * same per-item verdict the scanning station's sync gives. It also means
     * a participant is never emailed about a payment a later failure rolled
     * back.
     *
     * Two things are skipped rather than recorded over: a participant whose
     * own proof is waiting (that is a decision on the row, not a payment to
     * enter on top of it), and anyone who no longer holds a slot.
     *
     * @param  iterable<Registration>  $registrations
     * @param  array<string, mixed>  $data
     * @return array{recorded: list<string>, skipped: array<string, string>}
     */
    public static function recordForGroup(iterable $registrations, User $officer, array $data): array
    {
        $recorded = [];
        $skipped = [];

        foreach ($registrations as $registration) {
            $registration->loadMissing(['training', 'payments', 'user']);
            $name = (string) $registration->user->name;

            if (! $registration->status->occupiesSlot()) {
                $skipped[$name] = 'no longer holds a slot';

                continue;
            }

            if ($registration->payments->contains(fn (Payment $payment) => $payment->status->isPending())) {
                $skipped[$name] = 'their own proof is waiting for verification';

                continue;
            }

            try {
                self::recordAtCounter($registration, $officer, [...$data, 'prime_hrm_discount' => false]);
                $recorded[] = $name;
            } catch (ValidationException $e) {
                $skipped[$name] = mb_strtolower(rtrim((string) collect($e->errors())->flatten()->first(), '.'));
            }
        }

        return ['recorded' => $recorded, 'skipped' => $skipped];
    }

    /**
     * Correct and resubmit a rejected payment.
     *
     * The one loop in the payment lifecycle, the same move
     * SupervisoryDocumentService::resubmit() makes for a rejected supporting
     * document: the mistake that got a payment sent back — the wrong
     * screenshot, a blurry photo, a mistyped reference number — is exactly
     * the kind a participant can see and fix themselves, and until this
     * existed the only way back from a rejection was asking the office to
     * intervene, or filing an entirely separate payment and leaving the
     * wrong one sitting in their history unexplained.
     *
     * Locked and re-checked against PaymentStatus::allowsResubmission() the
     * same way decide() locks before deciding: the status this reads has to
     * be the live one, not the one the page had open, or a payment an
     * officer rejects in the moment between the participant opening the form
     * and submitting it would be silently overwritten back to Pending.
     *
     * The verdict is cleared, not kept — `rejection_reason`, `verified_by`
     * and `verified_at` all described the *previous* attempt, and leaving
     * them in place on a payment that once again reads Pending would tell
     * the next reviewer a decision was already made on the very submission
     * waiting for one.
     *
     * @param  array{amount: mixed, payment_method: string, payment_date: mixed,
     *               reference_number?: ?string, proof_path?: ?string}  $data
     */
    public static function resubmit(Payment $payment, array $data): Payment
    {
        $payment = DB::transaction(function () use ($payment, $data) {
            $locked = Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->allowsResubmission()) {
                throw ValidationException::withMessages([
                    'payment' => "A {$locked->status->label()} payment cannot be resubmitted.",
                ]);
            }

            $from = $locked->status;

            $locked->forceFill([
                'status' => PaymentStatus::Pending,
                'amount' => $data['amount'],
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'payment_date' => $data['payment_date'],
                'proof_path' => $data['proof_path'] ?? $locked->proof_path,
                'rejection_reason' => null,
                'verified_by' => null,
                'verified_at' => null,
            ])->save();

            ActivityLogger::recordTransition(
                'payment.resubmitted',
                $locked,
                $from,
                PaymentStatus::Pending,
                'Payment corrected and resubmitted for verification.',
                ['amount' => (float) $locked->amount],
                $locked->user,
            );

            return $locked;
        });

        return $payment;
    }

    /**
     * Record a payment taken at the counter, already verified.
     *
     * v1's `payment-actions.php` let staff set a registration's payment status
     * to "paid" outright, typing in the OR number, its date, and the collecting
     * officer. That is not an edge case: the participant paid cash at the desk
     * and walked away with the receipt, so there is nothing for them to upload
     * and nothing to review. v2 had no way to express it — the whole payments
     * screen only reviews what a participant submitted — which left the office
     * unable to record over-the-counter money at all.
     *
     * The payment is created pending and then goes through decide() like any
     * other, deliberately: this adds a way to *reach* verified, not a second
     * definition of it, so the activity trail, the participant's notification,
     * and the OR stamp are identical to a counter-verified upload.
     *
     * @param  array{amount: mixed, payment_method: string, payment_date: mixed,
     *               reference_number?: ?string, or_number?: ?string, or_date?: ?string,
     *               collecting_officer_id?: int|null, remarks?: ?string,
     *               prime_hrm_discount?: bool}  $data
     */
    public static function recordAtCounter(Registration $registration, User $officer, array $data): Payment
    {
        $registration->loadMissing(['training', 'payments']);

        OwnRecord::refuse($officer, $registration->user_id, 'payment');

        if (! $registration->feeApplies()) {
            throw ValidationException::withMessages([
                'payment' => 'This participant has no fee to pay.',
            ]);
        }

        /*
         * Cleared, not merely settled.
         *
         * A promissory note settles the registration — it holds the slot — but
         * the money has not arrived, and the commonest way it arrives is the
         * participant walking up to the counter with cash. Refusing that
         * because the note "already settled" would leave the office unable to
         * record the very payment the note was written against, and the
         * certificate withheld forever. Only an actually-paid fee is a reason
         * to turn a second payment away.
         */
        if ($registration->hasClearedFee()) {
            throw ValidationException::withMessages([
                'payment' => 'This registration has already been paid.',
            ]);
        }

        /*
         * The PRIME-HRM discount overrides whatever amount was posted rather
         * than trusting it. The officer ticks a box; the figures are the
         * office's to compute, and an amount that arrived over the wire is one
         * that could have been edited on the way.
         */
        $discounted = (bool) ($data['prime_hrm_discount'] ?? false);
        $breakdown = self::primeHrmBreakdown($registration->training);

        /*
         * Created under the registration's own lock.
         *
         * This was the one money path in the file without one. Every sibling —
         * decide(), RefundService, RegistrationService::register,
         * CertificateService::release — takes a lockForUpdate and re-checks
         * state inside the transaction; this read hasClearedFee() outside any
         * transaction and then created a row, so two officers recording the
         * same participant's cash at the same moment both passed the check.
         * The OR number is no help here — it is deliberately not unique, since
         * one receipt can cover a group — so the lock is the only thing that
         * stops the office collecting once and recording twice.
         *
         * The registration is what gets locked rather than the payment, because
         * the thing being guarded is "does this registration already have money
         * against it" — a row that does not exist yet cannot be locked.
         */
        $payment = DB::transaction(function () use ($registration, $data, $discounted, $breakdown) {
            $locked = Registration::whereKey($registration->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $locked->load('payments');

            if ($locked->hasClearedFee()) {
                throw ValidationException::withMessages([
                    'payment' => 'This registration has already been paid.',
                ]);
            }

            return Payment::create([
                'registration_id' => $locked->getKey(),
                'user_id' => $locked->user_id,
                'training_id' => $locked->training_id,
                'amount' => $discounted ? $breakdown['net'] : $data['amount'],
                'prime_hrm_discount' => $discounted,
                'discount_amount' => $discounted ? $breakdown['discount'] : 0,
                'payment_method' => $data['payment_method'],
                'reference_number' => $data['reference_number'] ?? null,
                'payment_date' => $data['payment_date'],
            ]);
        });

        // Distinguishes "taken at the counter" from "submitted by the
        // participant" in the payment's history; the verification below logs
        // the receipt.
        ActivityLogger::record(
            'payment.recorded',
            $payment,
            'Payment recorded at the counter.',
            ['amount' => (float) $payment->amount, 'method' => $payment->payment_method->value],
            $officer,
        );

        return self::verify($payment, $officer, $data['remarks'] ?? null, [
            'or_number' => $data['or_number'] ?? null,
            'or_date' => $data['or_date'] ?? null,
            'collecting_officer_id' => $data['collecting_officer_id'] ?? null,
        ]);
    }

    /**
     * Change a fee the office has already accepted, back to unpaid or to a
     * promissory note.
     *
     * The accepted payment is voided, never edited or deleted: its receipt was
     * issued, and finance has to be able to find what became of it. The
     * registration keeps its slot, which is HRD's to take away.
     *
     * @param  'unpaid'|'promissory'  $to
     */
    public static function override(Registration $registration, string $to, User $officer, string $reason): void
    {
        OwnRecord::refuse($officer, $registration->user_id, 'status');

        $refuse = fn (string $message) => throw ValidationException::withMessages(['status' => $message]);

        $notify = DB::transaction(function () use ($registration, $to, $officer, $reason, $refuse): ?Payment {
            $locked = Registration::with(['training', 'certificate'])
                ->whereKey($registration->getKey())
                ->lockForUpdate()
                ->firstOrFail();

            $accepted = $locked->payments()
                ->where('status', PaymentStatus::Verified)
                ->with(['refundRequests', 'physicalOrRequests'])
                ->lockForUpdate()
                ->get();

            // A note stays when the money that cleared it is taken back.
            $voiding = $to === 'promissory'
                ? $accepted->filter(fn (Payment $payment) => $payment->payment_method->isSettlement())
                : $accepted;

            if ($voiding->isEmpty()) {
                $refuse('There is no accepted payment to change.');
            }

            if (! $locked->status->occupiesSlot()) {
                $refuse('This participant no longer holds a slot. Money already paid goes through a refund.');
            }

            if ($to === 'promissory' && ! $locked->training->accepts_promissory) {
                $refuse('This training does not accept promissory notes.');
            }

            if ($locked->certificate?->isReleased() && ! $locked->certificate->isRevoked()) {
                $refuse('A certificate has been issued on this payment. HRD has to revoke it first.');
            }

            foreach ($voiding as $payment) {
                if ($payment->hasPendingRefund() || $payment->hasBeenRefunded()) {
                    $refuse('This payment has a refund request, so it can no longer be changed.');
                }

                if ($payment->hasPendingPhysicalOrRequest() || $payment->hasDeliveredPhysicalOrRequest()) {
                    $refuse('The printed receipt for this payment was already requested, so it can no longer be changed.');
                }
            }

            foreach ($voiding as $payment) {
                $payment->forceFill(['status' => PaymentStatus::Voided, 'rejection_reason' => $reason])->save();

                ActivityLogger::recordTransition(
                    'payment.voided',
                    $payment,
                    PaymentStatus::Verified,
                    PaymentStatus::Voided,
                    sprintf('PHP %s voided by %s.', number_format((float) $payment->amount, 2), $officer->name),
                    ['amount' => (float) $payment->amount, 'reason' => $reason, 'or_number' => $payment->or_number],
                    $officer,
                );
            }

            if ($to === 'promissory' && $voiding->count() === $accepted->count()) {
                // Sends its own notice, so the void does not need a second one.
                self::recordAtCounter($locked, $officer, [
                    'amount' => $locked->training->payment_amount,
                    'payment_method' => PaymentMethod::Promissory->value,
                    'payment_date' => now()->toDateString(),
                    'remarks' => $reason,
                    'prime_hrm_discount' => $voiding->contains('prime_hrm_discount', true),
                ]);

                return null;
            }

            return $voiding->last();
        });

        if ($notify !== null) {
            $notify->loadMissing(['user', 'training']);
            $notify->user->notify(new PaymentReviewed($notify));
        }
    }

    /**
     * @param  array{or_number?: ?string, or_date?: ?string, collecting_officer_id?: int|null}  $receipt
     */
    private static function decide(
        Payment $payment,
        PaymentStatus $decision,
        User $officer,
        ?string $reason,
        array $receipt = []
    ): Payment {
        OwnRecord::refuse($officer, $payment->user_id, 'payment');

        if ($decision === PaymentStatus::Rejected && blank($reason)) {
            throw ValidationException::withMessages([
                'rejection_reason' => 'Give a reason when rejecting a payment.',
            ]);
        }

        $payment = DB::transaction(function () use ($payment, $decision, $officer, $reason, $receipt) {
            $locked = Payment::whereKey($payment->getKey())->lockForUpdate()->firstOrFail();

            if (! $locked->status->isPending()) {
                throw ValidationException::withMessages([
                    'payment' => "This payment has already been {$locked->status->label()}.",
                ]);
            }

            $issued = $decision === PaymentStatus::Verified && filled($receipt['or_number'] ?? null);

            $locked->forceFill([
                'status' => $decision,
                'verified_by' => $officer->getKey(),
                'verified_at' => now(),
                'rejection_reason' => $decision === PaymentStatus::Rejected ? $reason : null,
                'remarks' => $decision === PaymentStatus::Verified ? $reason : $locked->remarks,
                'or_number' => $issued ? $receipt['or_number'] : $locked->or_number,
                // Defaults to today rather than left null: an OR always has a
                // date, and the officer entering the number is issuing it now.
                'or_date' => $issued ? ($receipt['or_date'] ?? now()->toDateString()) : $locked->or_date,
                // The officer who verified is the one who issued it — unless
                // the caller names someone else, which is how HRD records money
                // a field office actually collected.
                'collecting_officer_id' => $issued
                    ? ($receipt['collecting_officer_id'] ?? $officer->getKey())
                    : $locked->collecting_officer_id,
            ])->save();

            ActivityLogger::recordTransition(
                "payment.{$decision->value}",
                $locked,
                PaymentStatus::Pending,
                $decision,
                sprintf(
                    'PHP %s %s by %s.%s',
                    number_format((float) $locked->amount, 2),
                    $decision->label(),
                    $officer->name,
                    $locked->prime_hrm_discount
                        ? sprintf(' PRIME-HRM discount of PHP %s applied.', number_format((float) $locked->discount_amount, 2))
                        : '',
                ),
                [
                    'amount' => (float) $locked->amount,
                    'reason' => $reason,
                    // The OR is the number finance reconciles on, so it belongs
                    // in the trail rather than only on the row it stamped.
                    'or_number' => $issued ? $receipt['or_number'] : null,
                    // A discount is revenue the office chose to forgo. Who
                    // granted it, and how much, belongs in the trail rather
                    // than only in a column somebody has to go looking for.
                    'prime_hrm_discount' => (bool) $locked->prime_hrm_discount,
                    'discount_amount' => (float) $locked->discount_amount,
                ],
                $officer,
            );

            return $locked;
        });

        $payment->loadMissing(['user', 'training']);
        $payment->user->notify(new PaymentReviewed($payment));

        return $payment;
    }
}
