<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\RegistrationStatus;
use App\Enums\Role;
use App\Models\FieldOffice;
use App\Models\Payment;
use App\Models\PaymentSetting;
use App\Models\Profile;
use App\Models\RefundRequest;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Notifications\PaymentReviewed;
use App\Notifications\RefundReviewed;
use App\Notifications\RegistrationReviewed;
use App\Support\ParticipantAttention;
use App\Support\PaymentService;
use App\Support\RefundService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Notification;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * Payments and refunds, ported from v1's `upload-payment.php`,
 * `pending-payments.php`, `request-refund.php` and `refund-mgmt.php`.
 */
class PaymentTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();

        Storage::fake('local');
    }

    /**
     * A region-wide officer. Money is a matter of role — Field Office within
     * its office, HRD and superadmin across the region — so HRD is the
     * unscoped default.
     */
    private function officer(Role $role = Role::Admin): User
    {
        return User::factory()->create([
            'role' => $role,
            'profile_completed_at' => now(),
        ]);
    }

    private function participant(): User
    {
        $user = User::factory()->create(['profile_completed_at' => now()]);
        Profile::factory()->for($user)->create();

        return $user->refresh();
    }

    private function paidRegistration(User $participant): Registration
    {
        return Registration::factory()->approved()->create([
            'user_id' => $participant->getKey(),
            'training_id' => Training::factory()->create([
                'payment_required' => true,
                'payment_amount' => 1500,
            ])->getKey(),
        ]);
    }

    // --- Recording a payment ---------------------------------------------

    public function test_a_participant_can_upload_proof_of_payment(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Online->value,
                'reference_number' => 'REF123456789',
                'payment_date' => now()->subDay()->toDateString(),
                'proof' => UploadedFile::fake()->create('deposit-slip.pdf', 80, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $payment = Payment::sole();

        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame('1500.00', $payment->amount);
        Storage::disk('local')->assertExists($payment->proof_path);
    }

    /**
     * A promissory note is only on the table where the training offered one.
     *
     * Without this, the method is a way to claim a slot on a training the
     * office had decided must be paid up front.
     */
    public function test_a_promissory_note_is_refused_where_the_training_does_not_accept_one(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $registration->training->forceFill(['accepts_promissory' => false])->save();

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Promissory->value,
                'payment_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('payment_method');

        $registration->training->forceFill(['accepts_promissory' => true])->save();

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                // No reference number: a note is its own document.
                'payment_method' => PaymentMethod::Promissory->value,
                'payment_date' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(PaymentMethod::Promissory, Payment::sole()->payment_method);
    }

    /**
     * The reference number is no longer asked for, so it can no longer be
     * demanded — a rule requiring a field the form does not render would fail
     * every online payment with a message that has nowhere to appear.
     */
    public function test_a_non_cash_payment_no_longer_needs_a_reference_number(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        // Check rather than Online: both used to demand a reference, and this
        // is the one of the two that does not now demand proof instead, so the
        // assertion stays about the reference alone.
        $this->actingAs($participant)
            ->from('/my/payments')
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Check->value,
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $this->assertNull(Payment::sole()->reference_number);
    }

    /**
     * An online transfer has nothing else standing behind it — no counter
     * receipt, no signed note, nothing CSC's own records already show — so
     * unlike a method with its own paper, the slip *is* the only evidence the
     * money moved and its absence is refused rather than merely flagged.
     *
     * This reverses what the participant form used to do: refusing the
     * submission used to push everybody who cannot scan — no printer, a lost
     * slip, a transfer somebody else made — through the counter, and the
     * queue was told about the gap instead. The office decided that trade the
     * other way — see PaymentMethod::requiresProof().
     */
    public function test_an_online_transfer_without_proof_is_refused(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->from('/my/payments')
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Online->value,
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHasErrors('proof');

        $this->assertSame(0, Payment::count());
    }

    public function test_an_oversized_proof_is_refused_in_megabytes(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->from('/my/payments')
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Online->value,
                'payment_date' => now()->subDay()->toDateString(),
                'proof' => UploadedFile::fake()->create('slip.pdf', 6000, 'application/pdf'),
            ])
            ->assertSessionHasErrors(['proof' => 'The proof field must not be greater than 5 MB.']);

        $this->assertSame(0, Payment::count());
    }

    /**
     * Official receipt is the one method left where a missing document is a
     * gap for staff to chase rather than a wall for the participant: its
     * whole purpose is filing a claim CSC's own records do not show, and
     * demanding the one document that stands for the claim would refuse the
     * very case the method exists for. See PaymentMethod::expectsProof() vs
     * ::requiresProof().
     */
    public function test_the_verification_queue_flags_a_missing_slip(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)->post("/my/registrations/{$registration->id}/payments", [
            'amount' => 1500,
            'payment_method' => PaymentMethod::OfficialReceipt->value,
            'reference_number' => 'OR-2026-00123',
            'payment_date' => now()->subDay()->toDateString(),
        ]);

        $this->actingAs($this->officer())
            ->get('/admin/payments')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Payments/Index')
                ->where('payments.data.0.proof_missing', true)
            );
    }

    /**
     * Cash has a counter receipt and a promissory note is itself the document,
     * so neither is ever missing anything — flagging them would train staff to
     * ignore the flag.
     */
    public function test_a_method_that_expects_no_document_is_not_flagged(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHas('success');

        $this->actingAs($this->officer())
            ->get('/admin/payments')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.data.0.proof_missing', false)
            );
    }

    /**
     * Card payments are no longer offered, but three of them are already in the
     * table. The case has to survive so those rows still cast — it is the
     * dropdown that stops listing it.
     */
    public function test_credit_card_is_retired_from_the_dropdown_but_still_reads(): void
    {
        $offered = array_column(PaymentMethod::options(), 'value');

        $this->assertNotContains(PaymentMethod::CreditCard->value, $offered);
        $this->assertContains(PaymentMethod::Lddap->value, $offered);

        // The stored value still resolves, which is the whole point of keeping it.
        $this->assertSame(PaymentMethod::CreditCard, PaymentMethod::from('credit_card'));
    }

    public function test_an_agency_can_settle_by_lddap(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Lddap->value,
                'payment_date' => now()->subDay()->toDateString(),
                // Required like every other bank-settled method — the ADA
                // itself is the only evidence CSC has that the agency's
                // accountant actually drew on it.
                'proof' => UploadedFile::fake()->create('ada.pdf', 60, 'application/pdf'),
            ])
            ->assertSessionHas('success');

        $this->assertSame(PaymentMethod::Lddap, Payment::sole()->payment_method);
    }

    // --- Deposit slips -------------------------------------------------

    public function test_the_deposit_slip_methods_are_offered(): void
    {
        $offered = collect(PaymentMethod::options())->keyBy('value');

        $this->assertSame('Cash Deposit Slip', $offered['cash_deposit_slip']['label']);
        $this->assertSame('Check Deposit Slip', $offered['check_deposit_slip']['label']);
        $this->assertTrue($offered['cash_deposit_slip']['requires_proof']);
        $this->assertTrue($offered['check_deposit_slip']['requires_proof']);
    }

    /**
     * A cash or cheque deposited over a bank counter, distinct from Cash and
     * Check — those are the walk-in case where the collecting officer has the
     * money (or the cheque) in hand and there is nothing to attach. A deposit
     * slip is the only evidence CSC has that this happened at all, so unlike
     * the walk-in pair it is refused without one.
     */
    public function test_a_cash_deposit_slip_requires_proof(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::CashDepositSlip->value,
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHasErrors('proof');

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::CashDepositSlip->value,
                'payment_date' => now()->subDay()->toDateString(),
                'proof' => UploadedFile::fake()->create('cash-deposit-slip.jpg', 60, 'image/jpeg'),
            ])
            ->assertSessionHas('success');

        $this->assertSame(PaymentMethod::CashDepositSlip, Payment::sole()->payment_method);
    }

    public function test_a_check_deposit_slip_requires_proof(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::CheckDepositSlip->value,
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHasErrors('proof');

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::CheckDepositSlip->value,
                'payment_date' => now()->subDay()->toDateString(),
                'proof' => UploadedFile::fake()->create('check-deposit-slip.jpg', 60, 'image/jpeg'),
            ])
            ->assertSessionHas('success');

        $this->assertSame(PaymentMethod::CheckDepositSlip, Payment::sole()->payment_method);
    }

    /**
     * The walk-in pair stays exempt: the collecting officer already has the
     * cash or the cheque in hand, so there is nothing for the participant to
     * attach — unlike the deposit-slip pair above, which exist for exactly
     * the case where the money never crossed a CSC counter at all.
     */
    public function test_walk_in_cash_and_check_still_do_not_require_proof(): void
    {
        $participant = $this->participant();

        foreach ([PaymentMethod::Cash, PaymentMethod::Check] as $method) {
            $registration = $this->paidRegistration($participant);

            $this->actingAs($participant)
                ->post("/my/registrations/{$registration->id}/payments", [
                    'amount' => 1500,
                    'payment_method' => $method->value,
                    'payment_date' => now()->subDay()->toDateString(),
                ])
                ->assertSessionHasNoErrors()
                ->assertSessionHas('success');
        }
    }

    /**
     * A fee already paid at a counter that never made it into the system —
     * neither the registration nor the field office's own record shows it.
     * The OR number is the one thing that lets staff go chase it down, so
     * unlike every other method it is required here, not merely accepted.
     */
    public function test_an_official_receipt_payment_requires_the_or_number(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->from('/my/payments')
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::OfficialReceipt->value,
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHasErrors('reference_number');

        $this->assertSame(0, Payment::count());
    }

    public function test_an_official_receipt_payment_is_accepted_with_its_or_number(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::OfficialReceipt->value,
                'reference_number' => 'OR-2026-001234',
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success');

        $payment = Payment::sole();
        $this->assertSame(PaymentMethod::OfficialReceipt, $payment->payment_method);
        $this->assertSame('OR-2026-001234', $payment->reference_number);
    }

    /** A photo of the receipt is expected the same way an online slip is — asked for, not demanded. */
    public function test_an_official_receipt_without_a_photo_is_flagged_in_the_queue(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)->post("/my/registrations/{$registration->id}/payments", [
            'amount' => 1500,
            'payment_method' => PaymentMethod::OfficialReceipt->value,
            'reference_number' => 'OR-2026-005678',
            'payment_date' => now()->subDay()->toDateString(),
        ]);

        $this->actingAs($this->officer())
            ->get('/admin/payments')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('payments.data.0.proof_missing', true)
            );
    }

    /** Still stored when something does send one — staff entry, imports, history. */
    public function test_a_reference_number_is_kept_when_one_is_supplied(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Check->value,
                'reference_number' => 'REF123456789',
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertSessionHas('success');

        $this->assertSame('REF123456789', Payment::sole()->reference_number);
    }

    public function test_a_future_dated_payment_is_refused(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->from('/my/payments')
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->addWeek()->toDateString(),
            ])
            ->assertSessionHasErrors('payment_date');
    }

    public function test_payment_cannot_be_recorded_against_a_free_training(): void
    {
        $participant = $this->participant();
        $registration = Registration::factory()->approved()->create([
            'user_id' => $participant->getKey(),
            'training_id' => Training::factory()->create()->getKey(),
        ]);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
            ])
            ->assertNotFound();
    }

    public function test_a_participant_cannot_pay_against_someone_elses_registration(): void
    {
        $registration = $this->paidRegistration($this->participant());

        $this->actingAs($this->participant())
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
            ])
            ->assertForbidden();
    }

    // --- Resubmitting a rejected payment -----------------------------------

    public function test_a_participant_can_correct_and_resubmit_a_rejected_payment(): void
    {
        $participant = $this->participant();
        $payment = Payment::factory()->rejected()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
        ]);

        $this->actingAs($participant)
            ->post("/my/payments/{$payment->id}/resubmit", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Online->value,
                'reference_number' => 'REF987654321',
                'payment_date' => now()->subDay()->toDateString(),
                'proof' => UploadedFile::fake()->create('corrected-slip.pdf', 80, 'application/pdf'),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $payment->refresh();

        $this->assertSame(PaymentStatus::Pending, $payment->status);
        $this->assertSame('REF987654321', $payment->reference_number);
        $this->assertNull($payment->rejection_reason);
        $this->assertNull($payment->verified_by);
        $this->assertNull($payment->verified_at);
        Storage::disk('local')->assertExists($payment->proof_path);
    }

    /** Resubmitting without a new file keeps the one already on record. */
    public function test_resubmitting_without_a_new_file_keeps_the_existing_proof(): void
    {
        $participant = $this->participant();
        $payment = Payment::factory()->rejected()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
            'proof_path' => 'payment-proofs/original.pdf',
        ]);

        $this->actingAs($participant)
            ->post("/my/payments/{$payment->id}/resubmit", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Online->value,
                'reference_number' => 'REF987654321',
                'payment_date' => now()->subDay()->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame('payment-proofs/original.pdf', $payment->fresh()->proof_path);
    }

    public function test_a_pending_payment_cannot_be_resubmitted(): void
    {
        $participant = $this->participant();
        $payment = Payment::factory()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
        ]);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('cannot be resubmitted');

        PaymentService::resubmit($payment, [
            'amount' => 1500,
            'payment_method' => PaymentMethod::Online->value,
            'payment_date' => now()->toDateString(),
        ]);
    }

    public function test_a_verified_payment_cannot_be_resubmitted(): void
    {
        $participant = $this->participant();
        $payment = Payment::factory()->verified()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
        ]);

        $this->actingAs($participant)
            // Cash rather than Online: this test is about the status guard,
            // not the proof requirement, and Cash needs no file to reach it.
            ->post("/my/payments/{$payment->id}/resubmit", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('payment');

        $this->assertSame(PaymentStatus::Verified, $payment->fresh()->status);
    }

    public function test_a_participant_cannot_resubmit_someone_elses_payment(): void
    {
        $payment = Payment::factory()->rejected()->create();

        $this->actingAs($this->participant())
            ->post("/my/payments/{$payment->id}/resubmit", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Online->value,
                'payment_date' => now()->toDateString(),
            ])
            ->assertForbidden();
    }

    // --- Verification -----------------------------------------------------

    public function test_a_collecting_officer_can_verify_a_payment(): void
    {
        $payment = Payment::factory()->create(['payment_method' => PaymentMethod::Online]);

        $this->actingAs($this->officer())
            ->post("/admin/payments/{$payment->id}/review", [
                'decision' => 'verified',
                'or_number' => 'OR-1001',
                'or_date' => now()->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(PaymentStatus::Verified, $payment->fresh()->status);
        $this->assertNotNull($payment->fresh()->verified_at);
        $this->assertSame('OR-1001', $payment->fresh()->or_number);
    }

    public function test_verifying_a_paid_fee_requires_the_or_number_and_date(): void
    {
        /*
         * Verifying money issues the receipt finance reconciles on, so a fee
         * cannot be marked paid without one. Both fields, each on its own.
         */
        $payment = Payment::factory()->create(['payment_method' => PaymentMethod::Online]);
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post("/admin/payments/{$payment->id}/review", ['decision' => 'verified'])
            ->assertSessionHasErrors(['or_number', 'or_date']);

        $this->actingAs($officer)
            ->post("/admin/payments/{$payment->id}/review", [
                'decision' => 'verified',
                'or_number' => 'OR-2002',
            ])
            ->assertSessionHasErrors(['or_date']);

        $this->assertSame(PaymentStatus::Pending, $payment->fresh()->status);
    }

    public function test_a_promissory_note_and_a_rejection_need_no_or(): void
    {
        // No money has arrived on a note, so there is no receipt to record;
        // and a rejection issues nothing at all.
        $note = Payment::factory()->create(['payment_method' => PaymentMethod::Promissory]);
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post("/admin/payments/{$note->id}/review", ['decision' => 'verified'])
            ->assertSessionHasNoErrors();

        $this->assertSame(PaymentStatus::Verified, $note->fresh()->status);
        $this->assertNull($note->fresh()->or_number);

        $cash = Payment::factory()->create(['payment_method' => PaymentMethod::Online]);

        $this->actingAs($officer)
            ->post("/admin/payments/{$cash->id}/review", [
                'decision' => 'rejected',
                'remarks' => 'The slip is for a different amount.',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(PaymentStatus::Rejected, $cash->fresh()->status);
    }

    public function test_rejecting_a_payment_requires_a_reason(): void
    {
        $payment = Payment::factory()->create();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Give a reason when rejecting');

        PaymentService::reject($payment, $this->officer(), '');
    }

    public function test_a_payment_cannot_be_reviewed_twice(): void
    {
        $payment = Payment::factory()->create();
        $officer = $this->officer();

        PaymentService::verify($payment, $officer);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already been');

        PaymentService::verify($payment->fresh(), $officer);
    }

    public function test_the_participant_is_notified_of_the_payment_decision(): void
    {
        Notification::fake();

        $participant = $this->participant();
        $payment = Payment::factory()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
        ]);

        PaymentService::verify($payment, $this->officer());

        Notification::assertSentTo($participant, PaymentReviewed::class);
    }

    public function test_the_payment_queue_turns_away_staff_who_do_not_handle_money(): void
    {
        // Management views statistics only, and carries no money by role.
        $management = User::factory()->create([
            'role' => Role::Management,
            'profile_completed_at' => now(),
        ]);

        $this->actingAs($management)->get('/admin/payments')->assertForbidden();
    }

    public function test_a_field_office_handles_payments_by_role(): void
    {
        /*
         * The designation used to be required, and an office whose account
         * was never ticked had no Payments menu at all — its participants'
         * proof waited in the queue with nobody able to see it. The role now
         * carries it; the scoping is what keeps it to the office's own people.
         */
        $office = FieldOffice::active()->first();
        $fieldOffice = User::factory()->create([
            'role' => Role::FieldOffice,
            'field_office_id' => $office->getKey(),
            'profile_completed_at' => now(),
        ]);

        $this->assertTrue($fieldOffice->collectsPayments());
        $this->assertTrue($fieldOffice->isScopedToFieldOffice());
        // It disburses its own refunds, so it reads the payee's account number.
        $this->assertTrue($fieldOffice->seesBankDetails());

        $this->actingAs($fieldOffice)
            ->get('/admin/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->where('canEditPaymentSettings', false));
    }

    public function test_only_hrd_changes_the_bank_deposit_details(): void
    {
        /*
         * One account for the whole region, printed on every payment prompt.
         * Verifying payments is the Field Office's job; moving where the
         * region's money goes is not — and was reachable from any designated
         * collector before this.
         */
        $details = [
            'bank_name' => 'Elsewhere Bank',
            'account_name' => 'Not CSC',
            'account_number' => '0000-1111',
        ];

        $fieldOffice = User::factory()->create([
            'role' => Role::FieldOffice,
            'field_office_id' => FieldOffice::active()->first()->getKey(),
            'profile_completed_at' => now(),
        ]);

        $this->actingAs($fieldOffice)
            ->post('/admin/payments/settings', $details)
            ->assertForbidden();

        $this->assertNotSame('0000-1111', PaymentSetting::current()->account_number);

        $this->flushSession();

        $this->actingAs($this->officer(Role::Admin))
            ->post('/admin/payments/settings', $details)
            ->assertRedirect();

        $this->assertSame('0000-1111', PaymentSetting::current()->account_number);
    }

    public function test_a_field_office_officer_keeps_both_the_till_and_the_scoping(): void
    {
        // The same person is scoped to their own office *and* takes money
        // for it, by role alone.
        //
        // Named explicitly rather than leaning on the default, which is an
        // unscoped collector so that the workflow tests are not all quietly
        // office-dependent.
        $officer = $this->officer(Role::FieldOffice);

        $this->actingAs($officer)->get('/admin/payments')->assertOk();

        $this->assertTrue($officer->isScopedToFieldOffice());
        $this->assertTrue($officer->collectsPayments());
    }

    public function test_handling_money_does_not_open_the_rest_of_the_admin_area(): void
    {
        // Collecting money is not a licence to edit reference data.
        $this->actingAs($this->officer(Role::FieldOffice))
            ->get('/admin/field-offices')
            ->assertForbidden();
    }

    public function test_proof_of_payment_is_not_publicly_readable(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)->post("/my/registrations/{$registration->id}/payments", [
            'amount' => 1500,
            'payment_method' => PaymentMethod::Cash->value,
            'payment_date' => now()->toDateString(),
            'proof' => UploadedFile::fake()->create('slip.pdf', 20, 'application/pdf'),
        ]);

        $payment = Payment::sole();

        $this->actingAs($participant)->get("/payments/{$payment->id}/proof")->assertOk();
        $this->actingAs($this->officer())->get("/payments/{$payment->id}/proof")->assertOk();
        $this->actingAs($this->participant())->get("/payments/{$payment->id}/proof")->assertForbidden();
    }

    // --- Official receipts -------------------------------------------------

    public function test_verifying_records_the_official_receipt_and_its_issuer(): void
    {
        $payment = Payment::factory()->create();
        $officer = $this->officer();

        $this->actingAs($officer)
            ->post("/admin/payments/{$payment->id}/review", [
                'decision' => PaymentStatus::Verified->value,
                'or_number' => 'OR-2026-00417',
                'or_date' => now()->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $payment = $payment->fresh();

        $this->assertSame('OR-2026-00417', $payment->or_number);
        $this->assertSame($officer->getKey(), $payment->collecting_officer_id);
        $this->assertNotNull($payment->or_date);
    }

    /**
     * The same OR number on two payments is a transcription slip or a
     * duplicate, and both are worth catching while the officer still has the
     * receipt in front of them.
     */
    public function test_one_official_receipt_can_cover_several_participants(): void
    {
        /*
         * An agency paying for a group gets one OR for all of them, and each
         * participant is a payment of their own. The number used to be unique,
         * which refused the second person on a perfectly real receipt — in
         * the validator and again in the database index behind it, so both
         * doors are exercised: an uploaded payment and a counter payment.
         */
        $officer = $this->officer();
        $first = Payment::factory()->create(['payment_method' => PaymentMethod::Online]);
        $second = Payment::factory()->create(['payment_method' => PaymentMethod::Online]);

        foreach ([$first, $second] as $payment) {
            $this->actingAs($officer)
                ->post("/admin/payments/{$payment->id}/review", [
                    'decision' => PaymentStatus::Verified->value,
                    'or_number' => 'OR-2026-00417',
                    'or_date' => now()->toDateString(),
                ])
                ->assertSessionHasNoErrors();
        }

        $third = $this->paidRegistration($this->participant());

        $this->actingAs($officer)
            ->post("/admin/registrations/{$third->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-2026-00417',
                'or_date' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(PaymentStatus::Verified, $first->fresh()->status);
        $this->assertSame(PaymentStatus::Verified, $second->fresh()->status);
        $this->assertSame(3, Payment::where('or_number', 'OR-2026-00417')->count());
    }

    /**
     * A promissory note is verified without a receipt — no money has arrived,
     * so there is nothing to issue an OR against.
     */
    public function test_a_payment_can_be_verified_without_a_receipt(): void
    {
        $payment = Payment::factory()->create(['payment_method' => PaymentMethod::Promissory]);

        $this->actingAs($this->officer())
            ->post("/admin/payments/{$payment->id}/review", [
                'decision' => PaymentStatus::Verified->value,
            ])
            ->assertSessionHas('success');

        $payment = $payment->fresh();

        $this->assertSame(PaymentStatus::Verified, $payment->status);
        $this->assertNull($payment->or_number);
        $this->assertNull($payment->collecting_officer_id);
    }

    // --- Refunds ----------------------------------------------------------

    /** The payee block every claim needs. */
    /** A registration whose fee is covered by an accepted promissory note. */
    private function acceptedNote(User $participant): Payment
    {
        $registration = $this->paidRegistration($participant);
        $registration->training->update(['accepts_promissory' => true]);

        return Payment::factory()->verified()->create([
            'registration_id' => $registration->getKey(),
            'user_id' => $participant->getKey(),
            'training_id' => $registration->training_id,
            'payment_method' => PaymentMethod::Promissory,
        ]);
    }

    public function test_a_fee_on_a_promissory_note_is_still_owed_and_can_be_paid(): void
    {
        $participant = $this->participant();
        $note = $this->acceptedNote($participant);

        $this->actingAs($participant)->get('/my/payments')->assertInertia(fn ($page) => $page
            ->has('awaitingPayment', 1)
            ->where('awaitingPayment.0.on_note', true)
            ->where('awaitingPayment.0.accepts_promissory', false)
            ->where('payments.0.is_note', true)
            ->where('payments.0.can_request_refund', false)
        );
        $this->assertCount(1, ParticipantAttention::for($participant)['payments']);

        $pay = fn (PaymentMethod $method) => $this->actingAs($participant)
            ->post("/my/registrations/{$note->registration_id}/payments", [
                'amount' => 1500,
                'payment_method' => $method->value,
                'payment_date' => now()->toDateString(),
                'proof' => UploadedFile::fake()->create('slip.pdf', 64, 'application/pdf'),
            ]);

        // A second note would settle nothing.
        $pay(PaymentMethod::Promissory)->assertSessionHasErrors('payment_method');
        $pay(PaymentMethod::Online)->assertSessionHasNoErrors();

        // With proof waiting on the office, it is no longer the participant's move.
        $this->actingAs($participant)->get('/my/payments')
            ->assertInertia(fn ($page) => $page->has('awaitingPayment', 0));
    }

    public function test_a_discounted_note_is_owed_at_the_discounted_amount(): void
    {
        $participant = $this->participant();
        $this->acceptedNote($participant)->forceFill(['amount' => 1350, 'prime_hrm_discount' => true])->save();

        $this->actingAs($participant)->get('/my/payments')
            ->assertInertia(fn ($page) => $page->where('awaitingPayment.0.amount', '1350.00'));
    }

    public function test_a_promissory_note_cannot_be_refunded(): void
    {
        $note = $this->acceptedNote($this->participant());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('no money was paid');

        $this->claim($note);
    }

    private function payee(array $overrides = []): array
    {
        return array_merge([
            'account_name' => 'Juan Dela Cruz',
            'bank_name' => 'Land Bank of the Philippines',
            'account_number' => '1234567890',
        ], $overrides);
    }

    private function claim(Payment $payment, string $reason = 'The training was cancelled.', ?float $amount = null): RefundRequest
    {
        return RefundService::request($payment, $reason, $this->payee(), $amount);
    }

    /** Walk a claim forward to a given stage, the way officers would. */
    private function advanceTo(RefundRequest $refund, RefundStatus $target): RefundRequest
    {
        $officer = $this->officer();

        while ($refund->status !== $target && $refund->status->next() !== null) {
            $refund = RefundService::advance($refund, $refund->status->next(), $officer);
        }

        return $refund;
    }

    public function test_only_a_verified_payment_can_be_refunded(): void
    {
        $payment = Payment::factory()->create();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('Only a verified payment');

        $this->claim($payment);
    }

    public function test_a_participant_can_claim_a_refund_on_a_verified_payment(): void
    {
        $participant = $this->participant();
        $payment = Payment::factory()->verified()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
        ]);

        $this->actingAs($participant)
            ->post("/my/payments/{$payment->id}/refund", $this->payee([
                'reason' => 'The training was cancelled by CSC.',
                'proof' => UploadedFile::fake()->create('receipt.pdf', 64, 'application/pdf'),
            ]))
            ->assertRedirect()
            ->assertSessionHas('success');

        $refund = RefundRequest::sole();

        $this->assertSame('1500.00', $refund->amount);
        $this->assertSame(RefundStatus::ForReview, $refund->status);
        $this->assertSame('Land Bank of the Philippines', $refund->bank_name);
        $this->assertNotNull($refund->proof_path);
        // The code is what the participant quotes on follow-up, so it has to
        // exist from the moment the claim does.
        $this->assertMatchesRegularExpression('/^RFD-\d{4}-\d{3}$/', $refund->request_code);
    }

    public function test_a_claim_without_bank_details_is_refused(): void
    {
        $participant = $this->participant();
        $payment = Payment::factory()->verified()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
        ]);

        $this->actingAs($participant)
            ->post("/my/payments/{$payment->id}/refund", [
                'reason' => 'The training was cancelled by CSC.',
            ])
            ->assertSessionHasErrors(['account_name', 'bank_name', 'account_number', 'proof']);

        $this->assertSame(0, RefundRequest::count());
    }

    public function test_a_refund_cannot_exceed_the_amount_paid(): void
    {
        $payment = Payment::factory()->verified()->create();

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('cannot exceed the amount paid');

        $this->claim($payment, 'A reason for the claim.', 5000);
    }

    public function test_a_second_open_refund_is_refused(): void
    {
        $payment = Payment::factory()->verified()->create();

        $this->claim($payment, 'First claim reason.');

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already in progress');

        $this->claim($payment->fresh(), 'Second claim reason.');
    }

    /**
     * The regression that motivated the rewrite: under the old three-status
     * shape a claim that had left review was no longer "pending", so a second
     * one could be filed against the same payment while the first sat at MSD.
     */
    public function test_a_claim_mid_pipeline_still_blocks_a_second_one(): void
    {
        $payment = Payment::factory()->verified()->create();

        $this->advanceTo($this->claim($payment), RefundStatus::ForwardedToMsd);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already in progress');

        $this->claim($payment->fresh(), 'Second claim reason.');
    }

    public function test_an_already_refunded_payment_cannot_be_claimed_again(): void
    {
        $payment = Payment::factory()->verified()->create();

        $this->advanceTo($this->claim($payment), RefundStatus::Refunded);

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already been refunded');

        $this->claim($payment->fresh(), 'Trying again.');
    }

    public function test_a_refund_walks_the_pipeline_one_stage_at_a_time(): void
    {
        $refund = $this->claim(Payment::factory()->verified()->create());
        $officer = $this->officer();

        foreach ([
            RefundStatus::Processing,
            RefundStatus::ForwardedToMsd,
            RefundStatus::ForRelease,
            RefundStatus::Refunded,
        ] as $stage) {
            $refund = RefundService::advance($refund, $stage, $officer);
            $this->assertSame($stage, $refund->status);
        }

        $this->assertNotNull($refund->refunded_at);
    }

    public function test_a_stage_cannot_be_skipped(): void
    {
        $refund = $this->claim(Payment::factory()->verified()->create());

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('cannot move straight to');

        RefundService::advance($refund, RefundStatus::Refunded, $this->officer());
    }

    public function test_a_settled_refund_cannot_be_moved_again(): void
    {
        $refund = $this->advanceTo(
            $this->claim(Payment::factory()->verified()->create()),
            RefundStatus::Refunded,
        );

        $this->expectException(ValidationException::class);
        $this->expectExceptionMessage('already Refunded');

        RefundService::advance($refund, RefundStatus::Refunded, $this->officer());
    }

    public function test_every_transition_is_logged_with_its_actor(): void
    {
        $officer = $this->officer();
        $refund = $this->claim(Payment::factory()->verified()->create());

        RefundService::advance($refund, RefundStatus::Processing, $officer, 'Documents complete.');

        $trail = $refund->fresh()->statusLogs;

        $this->assertCount(2, $trail);
        // The opening entry is the participant's, so it carries no staff actor.
        $this->assertNull($trail[0]->changed_by);
        $this->assertSame(RefundStatus::ForReview, $trail[0]->to_status);
        $this->assertSame($officer->getKey(), $trail[1]->changed_by);
        $this->assertSame(RefundStatus::ForReview, $trail[1]->from_status);
        $this->assertSame(RefundStatus::Processing, $trail[1]->to_status);
        $this->assertSame('Documents complete.', $trail[1]->notes);
    }

    public function test_an_officer_can_advance_a_refund_from_the_queue(): void
    {
        $refund = $this->claim(Payment::factory()->verified()->create());

        $this->actingAs($this->officer())
            ->post("/admin/refunds/{$refund->id}/review", [
                'decision' => 'advance',
                'target' => RefundStatus::Processing->value,
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $this->assertSame(RefundStatus::Processing, $refund->fresh()->status);
    }

    public function test_declining_a_refund_requires_a_reason(): void
    {
        $refund = $this->claim(Payment::factory()->verified()->create(), 'A claim reason.');

        $this->actingAs($this->officer())
            ->post("/admin/refunds/{$refund->id}/review", ['decision' => 'reject'])
            ->assertSessionHasErrors('rejection_reason');

        $this->assertSame(RefundStatus::ForReview, $refund->fresh()->status);
    }

    public function test_declining_a_refund_leaves_no_refunded_timestamp(): void
    {
        $refund = $this->claim(Payment::factory()->verified()->create(), 'A claim reason.');

        RefundService::reject($refund, $this->officer(), 'Outside the refund window.');

        $refund = $refund->fresh();

        $this->assertSame(RefundStatus::Rejected, $refund->status);
        $this->assertNull($refund->refunded_at);
        $this->assertSame('Outside the refund window.', $refund->rejection_reason);
    }

    /**
     * MSD can bounce a claim HRD already passed, so declining has to stay
     * reachable from the middle of the pipeline, not just its head.
     */
    public function test_a_refund_can_be_declined_mid_pipeline(): void
    {
        $refund = $this->advanceTo(
            $this->claim(Payment::factory()->verified()->create()),
            RefundStatus::ForwardedToMsd,
        );

        RefundService::reject($refund, $this->officer(), 'Account details did not match.');

        $this->assertSame(RefundStatus::Rejected, $refund->fresh()->status);
    }

    public function test_the_participant_is_notified_at_every_stage(): void
    {
        Notification::fake();

        $participant = $this->participant();
        $payment = Payment::factory()->verified()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
        ]);
        $refund = $this->claim($payment);
        $officer = $this->officer();

        RefundService::advance($refund, RefundStatus::Processing, $officer);
        RefundService::advance($refund->fresh(), RefundStatus::ForwardedToMsd, $officer);

        Notification::assertSentToTimes($participant, RefundReviewed::class, 2);
    }

    public function test_everyone_who_disburses_refunds_reads_the_full_account_number(): void
    {
        $refund = $this->claim(Payment::factory()->verified()->create());

        foreach ([Role::Admin, Role::SuperAdmin] as $role) {
            $this->flushSession();
            $this->actingAs($this->officer($role))
                ->get('/admin/payments')
                ->assertInertia(fn ($page) => $page->where('refunds.data.0.account_number', '1234567890'));
        }

        // The Field Office disburses its own office's refunds; Management
        // handles no money and never reaches the screen to see a number.
        $this->assertTrue($this->officer(Role::FieldOffice)->seesBankDetails());
        $this->assertFalse($this->officer(Role::Management)->seesBankDetails());

        $this->assertNotNull($refund->request_code);
    }

    public function test_refund_proof_is_reachable_by_its_owner_and_officers_only(): void
    {
        $participant = $this->participant();
        $payment = Payment::factory()->verified()->create([
            'registration_id' => $this->paidRegistration($participant)->getKey(),
            'user_id' => $participant->getKey(),
        ]);

        $this->actingAs($participant)->post("/my/payments/{$payment->id}/refund", $this->payee([
            'reason' => 'The training was cancelled by CSC.',
            'proof' => UploadedFile::fake()->create('receipt.pdf', 64, 'application/pdf'),
        ]));

        $refund = RefundRequest::sole();

        $this->actingAs($participant)->get("/refunds/{$refund->id}/proof")->assertOk();
        $this->actingAs($this->officer())->get("/refunds/{$refund->id}/proof")->assertOk();
        $this->actingAs($this->participant())->get("/refunds/{$refund->id}/proof")->assertForbidden();
    }

    // --- Screens ----------------------------------------------------------

    public function test_the_participant_page_lists_payments_and_what_is_still_owed(): void
    {
        $participant = $this->participant();
        $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->get('/my/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('My/Payments')
                ->has('awaitingPayment', 1)
                ->has('payments', 0)
            );
    }

    public function test_the_removed_collecting_officer_role_cannot_be_assigned(): void
    {
        $this->actingAs(User::factory()->create([
            'role' => Role::SuperAdmin,
            'profile_completed_at' => now(),
        ]))
            ->put('/admin/users/'.$this->officer(Role::Management)->id, [
                'name' => 'Cashier Two',
                'email' => 'cashier2@csc.gov.ph',
                'role' => 'collecting-officer',
            ])
            ->assertSessionHasErrors('role');
    }

    public function test_the_officer_queue_shows_pending_payments_by_default(): void
    {
        Payment::factory()->create();
        Payment::factory()->verified()->create();

        $this->actingAs($this->officer())
            ->get('/admin/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                ->component('Admin/Payments/Index')
                ->has('payments.data', 1)
            );
    }

    public function test_the_queue_carries_the_summary_counts_and_refund_pipeline(): void
    {
        $pending = Payment::factory()->create(['amount' => 1500]);
        $verified = Payment::factory()->verified()->create(['amount' => 2000]);
        Payment::factory()->rejected()->create(['amount' => 500]);
        $this->claim($verified);

        $this->actingAs($this->officer())
            ->get('/admin/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // The chips and summary count the whole queue, not the
                // default "pending" filter the rows are narrowed to.
                ->where('summary.pending.count', 1)
                ->where('summary.pending.amount', 1500)
                ->where('summary.verified.count', 1)
                ->where('summary.verified.amount', 2000)
                ->where('summary.rejected.count', 1)
                ->where('summary.rejected.amount', 500)
                ->where('summary.open_refunds.count', 1)
                ->where('paymentCounts.pending', 1)
                ->where('paymentCounts.verified', 1)
                ->where('paymentCounts.rejected', 1)
                ->where('refundCounts.for_review', 1)
                // The refunds list is its own paginated pipeline, carrying the
                // ordered stages the screen draws the timeline from.
                ->has('refunds.data', 1)
                ->where('refunds.data.0.status', 'for_review')
                ->where('refunds.data.0.next_stage.value', 'processing')
                ->where('refunds.data.0.can_act', true)
                ->has('refundPipeline')
            );
    }

    public function test_the_queue_carries_the_officers_remarks(): void
    {
        Payment::factory()->verified()->create(['remarks' => 'Paid at the branch counter.']);

        $this->actingAs($this->officer())
            ->get('/admin/payments?status=verified')
            ->assertInertia(fn ($page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.remarks', 'Paid at the branch counter.')
            );
    }

    public function test_the_queue_honours_the_search_and_method_filters(): void
    {
        $target = Payment::factory()->create([
            'amount' => 1000,
            'payment_method' => PaymentMethod::Cash->value,
            'or_number' => 'OR-SEARCH-1',
            'or_date' => now()->toDateString(),
        ]);
        Payment::factory()->create([
            'amount' => 900,
            'payment_method' => PaymentMethod::Online->value,
        ]);

        $this->actingAs($this->officer())
            ->get('/admin/payments?search=OR-SEARCH')
            ->assertInertia(fn ($page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.or_number', 'OR-SEARCH-1')
                ->where('filters.search', 'OR-SEARCH')
            );

        $this->actingAs($this->officer())
            ->get('/admin/payments?method=cash')
            ->assertInertia(fn ($page) => $page
                ->has('payments.data', 1)
                ->where('payments.data.0.id', $target->getKey())
                ->where('filters.method', 'cash')
            );
    }

    // --- Money taken at the counter (v1's payment-actions.php) ------------

    public function test_an_officer_can_record_a_payment_taken_at_the_counter(): void
    {
        Notification::fake();

        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);
        // HRD, so the registration is in scope whatever office the seeded
        // participant landed in; the scoped case has its own test below.
        $officer = $this->officer(Role::Admin);

        $this->actingAs($officer)
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-000123',
                'or_date' => now()->toDateString(),
            ])
            ->assertRedirect()
            ->assertSessionHas('success');

        $payment = Payment::where('registration_id', $registration->getKey())->sole();

        // Lands verified, not pending: there is nothing to review — the money
        // and the receipt both changed hands at the desk.
        $this->assertSame(PaymentStatus::Verified, $payment->status);
        $this->assertSame('OR-000123', $payment->or_number);
        // The officer who recorded it is the one accountable for the receipt.
        $this->assertSame($officer->getKey(), $payment->collecting_officer_id);
        $this->assertSame($officer->getKey(), $payment->verified_by);
        $this->assertTrue($registration->fresh()->hasClearedFee());

        // Same road as a reviewed upload, so the participant still hears about it.
        Notification::assertSentTo($participant, PaymentReviewed::class);
    }

    public function test_a_counter_payment_can_name_the_officer_who_collected_it(): void
    {
        $registration = $this->paidRegistration($this->participant());
        $collector = $this->officer();

        // HRD entering money a field office actually took.
        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-000456',
                'or_date' => now()->toDateString(),
                'collecting_officer_id' => $collector->getKey(),
            ])
            ->assertRedirect();

        $this->assertSame(
            $collector->getKey(),
            Payment::where('registration_id', $registration->getKey())->sole()->collecting_officer_id
        );
    }

    public function test_a_field_office_officer_collects_for_their_own_office_only(): void
    {
        [$mine, $theirs] = FieldOffice::active()->take(2)->get();

        $officer = User::factory()->create([
            'role' => Role::FieldOffice,
            'field_office_id' => $mine->getKey(),
            'profile_completed_at' => now(),
        ]);

        $ours = $this->participant();
        $ours->profile->update(['field_office_id' => $mine->getKey()]);

        $others = $this->participant();
        $others->profile->update(['field_office_id' => $theirs->getKey()]);

        $post = fn (Registration $registration, string $or) => $this->actingAs($officer)
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => $or,
                'or_date' => now()->toDateString(),
            ]);

        // The role grants the till and bounds the reach.
        $post($this->paidRegistration($ours), 'OR-100001')->assertRedirect();
        $post($this->paidRegistration($others), 'OR-100002')->assertNotFound();

        $this->assertSame(1, Payment::count());
    }

    public function test_participants_are_told_the_one_office_that_can_take_their_payment(): void
    {
        $participant = $this->participant();
        $payAt = fn () => $this->actingAs($participant->fresh())->get('/my/payments')->assertOk()->inertiaProps('pay_at');

        $office = FieldOffice::where('type', 'field_office')->firstOrFail();
        $participant->profile->update(['field_office_id' => $office->getKey()]);
        $this->assertStringContainsString($office->name, $payAt());

        // Outside the region, or filed under no office yet: HRD.
        foreach ([FieldOffice::where('type', 'division')->firstOrFail()->getKey(), null] as $outside) {
            $participant->profile->update(['field_office_id' => $outside]);
            $this->assertStringContainsString('Human Resource Division', $payAt());
        }
    }

    public function test_a_settled_registration_cannot_be_charged_twice(): void
    {
        $registration = $this->paidRegistration($this->participant());

        $record = fn (string $or) => $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => $or,
                'or_date' => now()->toDateString(),
            ]);

        $record('OR-000789')->assertRedirect();
        $record('OR-000790')->assertSessionHasErrors('payment');

        $this->assertSame(1, Payment::where('registration_id', $registration->getKey())->count());
    }

    /**
     * At the counter the OR number has its own field, so the receipt number is
     * not also asked for as a reference: the modal was putting two boxes for
     * one number in front of the officer, and the server was requiring the one
     * finance does not reconcile on.
     *
     * The participant's own form is the other way round and stays that way —
     * see test_an_official_receipt_payment_requires_the_or_number, which
     * demands `reference_number` there because that door has no OR field.
     */
    public function test_a_counter_official_receipt_needs_no_reference_number(): void
    {
        $registration = $this->paidRegistration($this->participant());

        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::OfficialReceipt->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-000900',
                'or_date' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $payment = Payment::sole();
        $this->assertSame('OR-000900', $payment->or_number);
        $this->assertNull($payment->reference_number);
    }

    /**
     * And where the field *is* offered — a cheque, a transfer — it is offered,
     * not demanded. The OR is this door's receipt; the reference is finance's
     * cross-reference and is often still on a document held by the agency while
     * the money is already in the till.
     */
    public function test_a_counter_reference_number_is_optional_but_kept(): void
    {
        $officer = $this->officer(Role::Admin);

        $this->actingAs($officer)
            ->post("/admin/registrations/{$this->paidRegistration($this->participant())->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Check->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-000901',
                'or_date' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertNull(Payment::where('or_number', 'OR-000901')->sole()->reference_number);

        $this->actingAs($officer)
            ->post("/admin/registrations/{$this->paidRegistration($this->participant())->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Check->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-000902',
                'or_date' => now()->toDateString(),
                'reference_number' => 'CHQ-77120',
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame('CHQ-77120', Payment::where('or_number', 'OR-000902')->sole()->reference_number);
    }

    public function test_a_settlement_payment_must_carry_an_official_receipt(): void
    {
        $registration = $this->paidRegistration($this->participant());

        // The OR stub is the whole reason this is recorded here rather than
        // reviewed, so cash without one is refused.
        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
            ])
            ->assertSessionHasErrors('or_number');

        $this->assertSame(0, Payment::where('registration_id', $registration->getKey())->count());
    }

    // --- PRIME-HRM 20% discount -------------------------------------------

    public function test_a_counter_payment_can_carry_the_prime_hrm_discount(): void
    {
        $registration = $this->paidRegistration($this->participant());

        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                // Deliberately wrong: the officer ticks a box, the server does
                // the arithmetic. A posted amount must not be able to steer it.
                'amount' => 9999,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-PRIME-01',
                'or_date' => now()->toDateString(),
                'prime_hrm_discount' => true,
            ])
            ->assertRedirect();

        $payment = Payment::sole();

        $this->assertTrue($payment->prime_hrm_discount);
        $this->assertSame('1200.00', $payment->amount);
        $this->assertSame('300.00', $payment->discount_amount);
        // The identity that makes the revenue report trustworthy.
        $this->assertSame(1500.0, $payment->grossAmount());
        $this->assertSame(20.0, $payment->discountRate());
    }

    public function test_a_payment_without_the_discount_records_no_forgone_revenue(): void
    {
        $registration = $this->paidRegistration($this->participant());

        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-FULL-01',
                'or_date' => now()->toDateString(),
            ])
            ->assertRedirect();

        $payment = Payment::sole();

        $this->assertFalse($payment->prime_hrm_discount);
        $this->assertSame('0.00', $payment->discount_amount);
        $this->assertSame(1500.0, $payment->grossAmount());
        $this->assertNull($payment->discountRate());
    }

    /**
     * The whole reason the peso value is stored rather than recomputed.
     */
    public function test_a_later_fee_change_cannot_rewrite_a_closed_payment(): void
    {
        $registration = $this->paidRegistration($this->participant());

        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1200,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-PRIME-02',
                'or_date' => now()->toDateString(),
                'prime_hrm_discount' => true,
            ])
            ->assertRedirect();

        // The course fee doubles next year.
        $registration->training->forceFill(['payment_amount' => 3000])->save();

        $payment = Payment::sole()->fresh();

        // Last year's receipt is untouched: still ₱1,200 collected against a
        // ₱1,500 fee. Recomputing from the training would have invented ₱600 of
        // discount nobody granted.
        $this->assertSame('1200.00', $payment->amount);
        $this->assertSame('300.00', $payment->discount_amount);
        $this->assertSame(1500.0, $payment->grossAmount());
    }

    public function test_the_discount_is_refused_on_a_training_with_no_fee(): void
    {
        $participant = $this->participant();
        $registration = Registration::factory()->approved()->create([
            'user_id' => $participant->getKey(),
            'training_id' => Training::factory()->create(['payment_required' => false])->getKey(),
        ]);

        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1200,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-PRIME-03',
                'or_date' => now()->toDateString(),
                'prime_hrm_discount' => true,
            ])
            ->assertSessionHasErrors('payment');

        $this->assertSame(0, Payment::count());
    }

    /**
     * A promissory note may carry the discount — the note is then written for
     * the discounted amount.
     */
    public function test_a_promissory_note_can_carry_the_discount(): void
    {
        $registration = $this->paidRegistration($this->participant());

        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Promissory->value,
                'payment_date' => now()->toDateString(),
                'prime_hrm_discount' => true,
            ])
            ->assertRedirect();

        $payment = Payment::sole();

        $this->assertSame('1200.00', $payment->amount);
        $this->assertSame('300.00', $payment->discount_amount);
    }

    public function test_an_uploaded_payment_can_be_verified_as_discounted(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        // The participant was quoted the discounted price and paid it.
        $payment = Payment::factory()->create([
            'registration_id' => $registration->getKey(),
            'user_id' => $participant->getKey(),
            'training_id' => $registration->training_id,
            'amount' => 1200,
            'status' => PaymentStatus::Pending,
        ]);

        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/payments/{$payment->id}/review", [
                'decision' => PaymentStatus::Verified->value,
                'or_number' => 'OR-PRIME-04',
                'or_date' => now()->toDateString(),
                'prime_hrm_discount' => true,
            ])
            ->assertRedirect();

        $payment->refresh();

        // The amount is a fact — the money already moved — so the discount
        // records why it fell short of the fee rather than changing it.
        $this->assertSame('1200.00', $payment->amount);
        $this->assertSame('300.00', $payment->discount_amount);
        $this->assertSame(PaymentStatus::Verified, $payment->status);
    }

    public function test_a_discount_that_does_not_reconcile_is_refused(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        // Paid the full fee, but the officer ticks the discount box.
        $payment = Payment::factory()->create([
            'registration_id' => $registration->getKey(),
            'user_id' => $participant->getKey(),
            'training_id' => $registration->training_id,
            'amount' => 1500,
            'status' => PaymentStatus::Pending,
        ]);

        $this->actingAs($this->officer(Role::Admin))
            ->post("/admin/payments/{$payment->id}/review", [
                'decision' => PaymentStatus::Verified->value,
                'or_number' => 'OR-PRIME-05',
                'or_date' => now()->toDateString(),
                'prime_hrm_discount' => true,
            ])
            ->assertSessionHasErrors('prime_hrm_discount');

        $payment->refresh();

        // Nothing recorded, nothing verified: an overpayment is a discrepancy
        // for the officer to resolve, not something to annotate away.
        $this->assertFalse($payment->prime_hrm_discount);
        $this->assertSame(PaymentStatus::Pending, $payment->status);
    }

    public function test_a_participant_cannot_grant_themselves_the_discount(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);

        $this->actingAs($participant)
            ->post("/my/registrations/{$registration->id}/payments", [
                'amount' => 1200,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'prime_hrm_discount' => true,
            ])
            ->assertRedirect();

        // The field is not part of the participant's form, so it is ignored
        // rather than honoured. The officer decides at verification.
        $payment = Payment::sole();

        $this->assertFalse($payment->prime_hrm_discount);
        $this->assertSame('0.00', $payment->discount_amount);
    }

    // --- Settling the fee confirms the slot --------------------------------

    /** A pending registration on a paid training, with a payment awaiting review. */
    private function pendingWithPayment(PaymentMethod $method = PaymentMethod::Cash): Payment
    {
        $participant = $this->participant();
        $registration = Registration::factory()->create([
            'user_id' => $participant->getKey(),
            'status' => RegistrationStatus::Pending,
            'training_id' => Training::factory()->create([
                'payment_required' => true,
                'payment_amount' => 1500,
            ])->getKey(),
        ]);

        return Payment::factory()->create([
            'registration_id' => $registration->getKey(),
            'user_id' => $participant->getKey(),
            'training_id' => $registration->training_id,
            'amount' => 1500,
            'payment_method' => $method,
            'status' => PaymentStatus::Pending,
        ]);
    }

    public function test_verifying_a_payment_confirms_the_slot(): void
    {
        Notification::fake();

        $payment = $this->pendingWithPayment();

        PaymentService::verify($payment, $this->officer(Role::Admin), null, ['or_number' => 'OR-AUTO-01']);

        $registration = $payment->registration->fresh();

        $this->assertSame(RegistrationStatus::Approved, $registration->status);
        // The officer who took the money is the one on record for the decision.
        $this->assertNotNull($registration->reviewed_by);
        $this->assertStringContainsString('fee was settled', $registration->review_remarks);
        // The participant hears they are confirmed, as with any approval.
        Notification::assertSentTo($payment->user, RegistrationReviewed::class);
    }

    /**
     * A note is not money, but the office has accepted it — so it confirms the
     * slot on the same terms. The certificate is still withheld until the money
     * actually arrives, which hasClearedFee() enforces separately.
     */
    public function test_a_verified_promissory_note_also_confirms_the_slot(): void
    {
        $payment = $this->pendingWithPayment(PaymentMethod::Promissory);

        PaymentService::verify($payment, $this->officer(Role::Admin));

        $registration = $payment->registration->fresh();

        $this->assertSame(RegistrationStatus::Approved, $registration->status);
        $this->assertTrue($registration->hasSettledFee());
        // Settled, but not cleared — no certificate on a promise.
        $this->assertFalse($registration->fresh()->load('payments')->hasClearedFee());
    }

    public function test_a_waitlisted_registration_is_not_approved_by_paying(): void
    {
        $payment = $this->pendingWithPayment();
        $payment->registration->forceFill(['status' => RegistrationStatus::Waitlisted])->save();

        PaymentService::verify($payment, $this->officer(Role::Admin), null, ['or_number' => 'OR-AUTO-02']);

        // A waitlisted registration holds no slot, so approving it here would
        // put the training over capacity. That is the office's call to make.
        $this->assertSame(RegistrationStatus::Waitlisted, $payment->registration->fresh()->status);
        // The money is still a fact — verification is not undone.
        $this->assertSame(PaymentStatus::Verified, $payment->fresh()->status);
    }

    public function test_paying_cannot_reverse_a_rejection(): void
    {
        $payment = $this->pendingWithPayment();
        $payment->registration->forceFill([
            'status' => RegistrationStatus::Rejected,
            'review_remarks' => 'Agency has already sent its maximum nominees.',
        ])->save();

        PaymentService::verify($payment, $this->officer(Role::Admin), null, ['or_number' => 'OR-AUTO-03']);

        $registration = $payment->registration->fresh();

        $this->assertSame(RegistrationStatus::Rejected, $registration->status);
        $this->assertSame('Agency has already sent its maximum nominees.', $registration->review_remarks);
    }

    public function test_an_already_approved_registration_is_left_alone(): void
    {
        $payment = $this->pendingWithPayment();
        $payment->registration->forceFill([
            'status' => RegistrationStatus::Approved,
            'review_remarks' => 'Approved by HRD on the nomination list.',
        ])->save();

        PaymentService::verify($payment, $this->officer(Role::Admin), null, ['or_number' => 'OR-AUTO-04']);

        // The original reviewer's note survives — the fee did not re-decide it.
        $this->assertSame(
            'Approved by HRD on the nomination list.',
            $payment->registration->fresh()->review_remarks
        );
    }

    public function test_a_rejected_registration_is_not_asked_to_pay(): void
    {
        $participant = $this->participant();
        $registration = $this->paidRegistration($participant);
        $registration->forceFill(['status' => RegistrationStatus::Rejected])->save();

        // Being shown a bank account for a training you were refused is wrong
        // on its own, and doubly so now that settling confirms the slot.
        $this->actingAs($participant)
            ->get('/my/payments')
            ->assertOk()
            ->assertInertia(fn ($page) => $page->has('awaitingPayment', 0));
    }

    // --- Revenue reporting -------------------------------------------------

    /**
     * Build a training with a mix of paying participants.
     *
     * @return array{0: Training, 1: User}
     */
    private function trainingWithRevenue(): array
    {
        $training = Training::factory()->create([
            'payment_required' => true,
            'payment_amount' => 1500,
        ]);

        $officer = $this->officer(Role::Admin);

        $pay = function (float $amount, bool $discounted, string $or, PaymentMethod $method) use ($training, $officer) {
            $participant = $this->participant();
            $registration = Registration::factory()->approved()->create([
                'user_id' => $participant->getKey(),
                'training_id' => $training->getKey(),
            ]);

            $this->actingAs($officer)->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => $amount,
                'payment_method' => $method->value,
                'payment_date' => now()->toDateString(),
                'or_number' => $or,
                'or_date' => now()->toDateString(),
                'prime_hrm_discount' => $discounted,
            ])->assertRedirect();
        };

        $pay(1500, false, 'OR-REV-01', PaymentMethod::Cash);
        $pay(1500, true, 'OR-REV-02', PaymentMethod::Cash);
        $pay(1500, true, 'OR-REV-03', PaymentMethod::Cash);
        // A promissory note: verified, but no money arrived.
        $pay(1500, false, 'OR-REV-04', PaymentMethod::Promissory);

        return [$training, $officer];
    }

    public function test_the_roster_reports_revenue_and_names_the_discounted(): void
    {
        [$training, $officer] = $this->trainingWithRevenue();

        $this->actingAs($officer)
            ->get("/admin/trainings/{$training->id}/roster")
            ->assertOk()
            ->assertInertia(fn ($page) => $page
                // Three settled payments assessed at ₱1,500 each.
                ->where('revenue.gross', 4500)
                ->where('revenue.discount', 600)
                ->where('revenue.collected', 3900)
                ->where('revenue.discounted_count', 2)
                // A note is verified but is not money, so it is counted apart
                // rather than folded into what was collected.
                ->where('revenue.promissory_count', 1)
                ->has('revenue.discounted', 2)
            );
    }

    public function test_revenue_totals_reconcile(): void
    {
        [$training, $officer] = $this->trainingWithRevenue();

        $this->actingAs($officer)
            ->get("/admin/trainings/{$training->id}/roster")
            ->assertOk()
            ->assertInertia(function ($page) {
                $revenue = $page->toArray()['props']['revenue'];

                // The identity the whole report rests on.
                $this->assertSame(
                    (float) $revenue['gross'],
                    (float) $revenue['collected'] + (float) $revenue['discount'],
                );
            });
    }

    public function test_the_revenue_export_identifies_the_discounted_participants(): void
    {
        [$training, $officer] = $this->trainingWithRevenue();

        $response = $this->actingAs($officer)
            ->get("/admin/exports/trainings/{$training->id}/revenue")
            ->assertOk();

        $csv = $response->streamedContent();

        $this->assertStringContainsString('PRIME-HRM Discount', $csv);
        // Spelled out for the person reconciling the sheet.
        $this->assertStringContainsString('Yes (20%)', $csv);
        $this->assertStringContainsString('OR-REV-02', $csv);
        // The full-price row is still there, marked as such.
        $this->assertStringContainsString('OR-REV-01', $csv);
    }

    public function test_the_revenue_export_is_closed_to_staff_who_do_not_handle_money(): void
    {
        [$training] = $this->trainingWithRevenue();

        $this->actingAs($this->staffWithoutTill())
            ->get("/admin/exports/trainings/{$training->id}/revenue")
            ->assertForbidden();
    }

    private function staffWithoutTill(): User
    {
        return User::factory()->create([
            'role' => Role::Management,
            'profile_completed_at' => now(),
        ]);
    }

    public function test_a_scoped_officer_cannot_record_against_another_office(): void
    {
        $registration = $this->paidRegistration($this->participant());

        // A field-office account with no office resolves to 0, matching nothing
        // — the same fail-closed rule the roster and directory use.
        $staff = User::factory()->create([
            'role' => Role::FieldOffice,
            'field_office_id' => null,
            'profile_completed_at' => now(),
        ]);

        $this->actingAs($staff)
            ->post("/admin/registrations/{$registration->id}/payment", [
                'amount' => 1500,
                'payment_method' => PaymentMethod::Cash->value,
                'payment_date' => now()->toDateString(),
                'or_number' => 'OR-000999',
                'or_date' => now()->toDateString(),
            ])
            // Not found rather than forbidden: the Field Office reaches the
            // endpoint by role, and it is the scope that refuses the row.
            ->assertNotFound();

        $this->assertSame(0, Payment::where('registration_id', $registration->getKey())->count());
    }
}
