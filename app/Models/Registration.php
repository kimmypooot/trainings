<?php

namespace App\Models;

use App\Enums\CertificateType;
use App\Enums\ChargeTo;
use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Enums\SupervisoryDocumentStatus;
use Database\Factories\RegistrationFactory;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Database\Eloquent\Factories\HasFactory;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;
use Illuminate\Support\Carbon;

/**
 * @property RegistrationStatus $status
 * @property ChargeTo|null $charge_to
 * @property SupervisoryDocumentStatus|null $supervisory_document_status
 * @property bool $fee_waived
 * @property bool $needs_certificate
 * @property bool $is_walk_in
 * @property Carbon|null $registered_at
 * @property Carbon|null $cancelled_at
 * @property Carbon|null $attended_at
 * @property Carbon|null $reviewed_at
 * @property Carbon|null $supervisory_document_reviewed_at
 * @property-read User $user
 * @property-read Training $training
 * @property-read Collection<int, Payment> $payments
 * @property-read Certificate|null $certificate
 *
 * Larastan reads casts from the `$casts` property, not the `casts()` method
 * this model uses, so without these every cast column resolves to its raw
 * database type and every relation to the generic `Model` — the same problem
 * `User` documents for its role and `ScanLink` for its datetimes. This is the
 * most-used model in the application, so the noise was the loudest here:
 * `$registration->user->name` read as an undefined property and
 * `$registration->status->label()` as a method call on a string.
 *
 * Statements of what the casts and relations already do, not suppressions — a
 * wrong comparison or a misspelled property still fails.
 */
#[Fillable([
    'user_id', 'training_id', 'status', 'charge_to', 'fee_waived', 'needs_certificate',
    'supporting_document_path', 'supervisory_document_status',
    'supervisory_document_reviewed_by', 'supervisory_document_reviewed_at',
    'supervisory_document_remarks', 'registered_at', 'is_walk_in', 'cancelled_at', 'attended_at',
    'reviewed_by', 'reviewed_at', 'review_remarks',
])]
class Registration extends Model
{
    /** @use HasFactory<RegistrationFactory> */
    use HasFactory;

    protected function casts(): array
    {
        return [
            'status' => RegistrationStatus::class,
            'charge_to' => ChargeTo::class,
            'fee_waived' => 'boolean',
            'needs_certificate' => 'boolean',
            'is_walk_in' => 'boolean',
            'registered_at' => 'datetime',
            'cancelled_at' => 'datetime',
            'attended_at' => 'datetime',
            'reviewed_at' => 'datetime',
            'supervisory_document_status' => SupervisoryDocumentStatus::class,
            'supervisory_document_reviewed_at' => 'datetime',
        ];
    }

    public function user(): BelongsTo
    {
        return $this->belongsTo(User::class);
    }

    public function training(): BelongsTo
    {
        return $this->belongsTo(Training::class);
    }

    /** The staff member who last verified or rejected the supervisory document. */
    public function supervisoryDocumentReviewer(): BelongsTo
    {
        return $this->belongsTo(User::class, 'supervisory_document_reviewed_by');
    }

    public function attendances(): HasMany
    {
        return $this->hasMany(Attendance::class);
    }

    /**
     * The certificate that proves completion, whichever format it was issued
     * in. A valid one comes before a revoked one; an Appearance never counts.
     *
     * @return HasOne<Certificate, $this>
     */
    public function certificate(): HasOne
    {
        return $this->hasOne(Certificate::class)
            ->whereNot('type', CertificateType::Appearance)
            ->orderByRaw('revoked_at IS NOT NULL')
            ->orderBy('id');
    }

    /** @return HasMany<Certificate, $this> */
    public function certificates(): HasMany
    {
        return $this->hasMany(Certificate::class);
    }

    /** The participant's end-of-day evaluations of this run's experts. */
    public function dayEvaluations(): HasMany
    {
        return $this->hasMany(TrainingDayEvaluation::class);
    }

    public function cancellationRequests(): HasMany
    {
        return $this->hasMany(CancellationRequest::class);
    }

    public function outputs(): HasMany
    {
        return $this->hasMany(RegistrationOutput::class);
    }

    /** @return HasMany<Payment, $this> */
    public function payments(): HasMany
    {
        return $this->hasMany(Payment::class);
    }

    /**
     * Whether the office has accepted *something* against this registration.
     *
     * Either money or a promissory note — both are verified by the collecting
     * officer, and both mean the office has agreed to let this person in. This
     * is the gate on attendance: the join link, the venue, the room.
     *
     * Verification is what counts, not the upload. A pending proof is a claim,
     * not a receipt, and treating it as one would admit anyone willing to
     * attach a screenshot.
     */
    public function hasSettledFee(): bool
    {
        if (! $this->feeApplies()) {
            return true;
        }

        return $this->payments->contains(
            fn (Payment $payment) => $payment->status === PaymentStatus::Verified
        );
    }

    /**
     * Whether this participant is charged at all: the training has a fee and it
     * was not waived (CSC employees). Every fee question starts here.
     */
    public function feeApplies(): bool
    {
        return $this->training->payment_required && ! $this->fee_waived;
    }

    /**
     * Whether the money itself has actually arrived.
     *
     * Deliberately stricter than hasSettledFee(): a promissory note gets the
     * participant through the door but not onto a certificate. The certificate
     * is the office's last piece of leverage over an unpaid fee, and issuing
     * one against a promise spends it for nothing.
     */
    public function hasClearedFee(): bool
    {
        if (! $this->feeApplies()) {
            return true;
        }

        return $this->payments->contains(
            fn (Payment $payment) => $payment->status === PaymentStatus::Verified
                && $payment->payment_method->isSettlement()
        );
    }

    /**
     * The query-side twin of hasSettledFee().
     *
     * This is the "has money on it" filter — paid *or* on a promissory note —
     * and it is what a reschedule asks: a participant who owes nothing can be
     * moved or dropped freely, while one the office is already holding a
     * payment or a signed promise for cannot be left on a run that will not
     * happen.
     *
     * A free training matches for the same reason hasSettledFee() returns true
     * on one: there is no fee to have settled.
     */
    public function scopeFeeSettled(Builder $query): Builder
    {
        return $query->where(fn (Builder $registration) => $registration
            ->where('fee_waived', true)
            ->orWhereHas('training', fn (Builder $training) => $training->where('payment_required', false))
            ->orWhereHas('payments', fn (Builder $payment) => $payment
                ->where('status', PaymentStatus::Verified)
            )
        );
    }

    /**
     * The query-side twin of hasClearedFee().
     *
     * Kept beside it so the two cannot drift: a certificate run that used a
     * looser filter than the service's own guard would just generate a batch of
     * exceptions, and one that used a stricter filter would silently skip
     * people who had paid.
     */
    public function scopeFeeCleared(Builder $query): Builder
    {
        return $query->where(fn (Builder $registration) => $registration
            ->where('fee_waived', true)
            ->orWhereHas('training', fn (Builder $training) => $training->where('payment_required', false))
            ->orWhereHas('payments', fn (Builder $payment) => $payment
                ->where('status', PaymentStatus::Verified)
                ->whereNot('payment_method', PaymentMethod::Promissory)
            )
        );
    }

    /**
     * Fees it is the participant's move to pay.
     *
     * Only a registration still holding a slot owes anything. An accepted
     * promissory note leaves the fee owed; a proof under review, or one
     * returned for correction, already has its own row to act on.
     */
    public function scopeAwaitingPayment(Builder $query): Builder
    {
        return $query
            ->whereIn('status', RegistrationStatus::occupying())
            ->where('fee_waived', false)
            ->whereHas('training', fn (Builder $training) => $training->where('payment_required', true))
            ->whereDoesntHave('payments', fn (Builder $payment) => $payment
                ->whereNot('status', PaymentStatus::Voided)
                ->whereNot(fn (Builder $note) => $note
                    ->where('status', PaymentStatus::Verified)
                    ->where('payment_method', PaymentMethod::Promissory)
                )
            );
    }

    /**
     * What is still to be paid: the training's fee, or the discounted figure
     * the office already granted on an accepted note.
     */
    public function amountOwed(): string
    {
        $discounted = $this->payments->first(
            fn (Payment $payment) => $payment->status === PaymentStatus::Verified && $payment->prime_hrm_discount
        );

        return $discounted->amount ?? $this->training->payment_amount;
    }

    /**
     * Whether the participant may see the training's join link.
     *
     * The fee must be settled, by payment or by an accepted promissory note:
     * an online run's link *is* the training, so handing it out before then
     * gives the whole thing away for free. Once it is, the link shows even if
     * the registration is still pending, because the office has already let
     * this person in.
     *
     * A free training has no fee to settle, so there approval is the gate;
     * otherwise the link would reach anyone who can click Register. Completed
     * counts too, since recordings often live behind the same link.
     */
    public function mayViewMeetingLink(): bool
    {
        if ($this->status === RegistrationStatus::Pending && ! $this->feeApplies()) {
            return false;
        }

        return $this->status->occupiesSlot() && $this->hasSettledFee();
    }

    /**
     * Whether the participant may still ask to withdraw. Once the training is
     * over there is no seat to give back, and approving would rewrite the
     * record of who was on it.
     */
    public function canBeWithdrawn(): bool
    {
        return $this->status->isCancellable()
            && $this->training->ends_at->isFuture()
            && ! $this->hasPendingCancellation();
    }

    /** A withdrawal already awaiting review — the slot is still held. */
    public function hasPendingCancellation(): bool
    {
        return $this->cancellationRequests
            ->contains(fn (CancellationRequest $request) => $request->status->isPending());
    }

    public function isActive(): bool
    {
        return $this->status->occupiesSlot();
    }

    /**
     * Days the participant was accounted for, out of the training's total.
     *
     * Reads from the loaded relation when it is there, so a roster listing does
     * not fire a query per row.
     */
    public function creditedDays(): int
    {
        return $this->attendances
            ->filter(fn (Attendance $attendance) => $attendance->credits())
            ->count();
    }

    /**
     * Whether attendance is sufficient to mark the registration complete.
     *
     * CSC requires the majority of days rather than a perfect record — a single
     * missed afternoon should not cost someone their certificate.
     */
    public function hasSufficientAttendance(): bool
    {
        $required = (int) ceil(max(1, $this->training->duration_days ?? 1) / 2);

        return $this->creditedDays() >= $required;
    }
}
