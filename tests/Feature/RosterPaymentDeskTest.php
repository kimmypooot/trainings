<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RefundStatus;
use App\Enums\RegistrationStatus;
use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Certificate;
use App\Models\FieldOffice;
use App\Models\Payment;
use App\Models\Profile;
use App\Models\RefundRequest;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Support\PaymentService;
use App\Support\RosterFilter;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The Field Office's payment desk, on the roster.
 *
 * Ported in spirit from OTRS's proof-of-payment screen: one training, the
 * office's own participants, each one's fee in the words the office used
 * there (Pending, For Verification, Paid, Promissory Note), a group payment
 * under one OR, and a per-participant history. Every new way in is scoped to
 * the office, and each has a case here that fails if it is not.
 */
class RosterPaymentDeskTest extends TestCase
{
    use RefreshDatabase;

    private Training $training;

    private FieldOffice $mine;

    private FieldOffice $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        $this->training = Training::factory()->create([
            'payment_required' => true,
            'payment_amount' => 1500,
            'accepts_promissory' => true,
            'duration_days' => 1,
        ]);

        [$this->mine, $this->theirs] = FieldOffice::active()->take(2)->get()->all();
    }

    private function fieldOffice(?FieldOffice $office = null): User
    {
        return User::factory()->create([
            'role' => Role::FieldOffice,
            'field_office_id' => ($office ?? $this->mine)->getKey(),
            'profile_completed_at' => now(),
        ]);
    }

    private function enrol(string $name, ?FieldOffice $office = null, RegistrationStatus $status = RegistrationStatus::Approved): Registration
    {
        $user = User::factory()->create(['name' => $name, 'profile_completed_at' => now()]);
        Profile::factory()->for($user)->create(['field_office_id' => ($office ?? $this->mine)->getKey()]);

        return Registration::factory()->create([
            'user_id' => $user->id,
            'training_id' => $this->training->id,
            'status' => $status,
        ]);
    }

    private function pay(Registration $registration, PaymentStatus $status, PaymentMethod $method = PaymentMethod::Online): Payment
    {
        return Payment::factory()->create([
            'registration_id' => $registration->id,
            'user_id' => $registration->user_id,
            'training_id' => $registration->training_id,
            'payment_method' => $method,
            'status' => $status,
            'proof_path' => 'payment-proofs/x.png',
            'or_number' => $status === PaymentStatus::Verified && $method->isSettlement() ? 'OR-77' : null,
        ]);
    }

    public function test_each_participant_carries_their_fee_in_the_offices_own_words(): void
    {
        $this->enrol('ALPHA UNPAID');
        $waiting = $this->enrol('BRAVO WAITING');
        $paid = $this->enrol('CHARLIE PAID');
        $noted = $this->enrol('DELTA NOTE');
        $returned = $this->enrol('ECHO RETURNED');
        $this->enrol('FOXTROT CANCELLED', null, RegistrationStatus::Cancelled);

        $pending = $this->pay($waiting, PaymentStatus::Pending);
        $this->pay($paid, PaymentStatus::Verified);
        $this->pay($noted, PaymentStatus::Verified, PaymentMethod::Promissory);
        $this->pay($returned, PaymentStatus::Rejected)->forceFill(['rejection_reason' => 'Wrong amount'])->save();

        $this->actingAs($this->fieldOffice())
            ->get("/admin/trainings/{$this->training->id}/roster")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                // Somebody cancelled owes nothing, so they are not on the
                // follow-up list; somebody returned is, because the next move
                // is theirs.
                ->where('counts.status.pending', 2)
                ->where('counts.status.for-verification', 1)
                ->where('counts.status.paid', 1)
                ->where('counts.status.promissory', 1)
                ->where('counts.status.cancelled', 1)
                ->where('registrations.data.1.name', 'BRAVO WAITING')
                ->where('registrations.data.1.payment.state', 'for-verification')
                ->where('registrations.data.1.payment.pending.id', $pending->id)
                ->where('registrations.data.1.payment.pending.proof_url', route('payments.proof', $pending))
                ->where('registrations.data.2.payment.state_label', 'Paid')
                ->where('registrations.data.2.payment.or_number', 'OR-77')
                ->where('registrations.data.3.payment.state_label', 'Promissory Note')
                ->where('registrations.data.4.payment.returned_reason', 'Wrong amount')
            );
    }

    public function test_the_unpaid_chip_is_the_follow_up_list_and_stays_in_the_office(): void
    {
        $this->enrol('ALPHA OWES');
        $this->pay($this->enrol('BRAVO PAID'), PaymentStatus::Verified);
        $this->enrol('ZULU OTHER OFFICE', $this->theirs);

        $this->actingAs($this->fieldOffice())
            ->get("/admin/trainings/{$this->training->id}/roster?status=pending")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('registrations.data', 1)
                ->where('registrations.data.0.name', 'ALPHA OWES')
                ->where('filters.status', 'pending')
                ->where('counts.status.all', 2)
            );
    }

    public function test_a_participant_has_one_status_and_leaving_the_run_outranks_the_fee(): void
    {
        $paid = $this->enrol('ALPHA');
        $this->pay($paid, PaymentStatus::Verified);
        $this->assertSame('paid', RosterFilter::standing($paid->refresh()));
        $this->assertSame('Paid', RosterFilter::standingLabel($paid));

        $paid->update(['status' => RegistrationStatus::Completed]);
        $this->assertSame('paid', RosterFilter::standing($paid));
        $this->assertSame('Completed', RosterFilter::standingLabel($paid));

        $paid->update(['status' => RegistrationStatus::Cancelled]);
        $this->assertSame('cancelled', RosterFilter::standing($paid));
        $this->assertSame('Cancelled', RosterFilter::standingLabel($paid));
        $this->assertSame('Pending', RosterFilter::standingLabel($this->enrol('BRAVO')));

        // Free is a free training, never a waived fee on a paid one.
        $waived = $this->enrol('CHARLIE');
        $waived->update(['status' => RegistrationStatus::Approved, 'fee_waived' => true]);
        $this->assertSame(['status' => 'approved', 'label' => 'Approved'], RosterFilter::badge($waived));
        $waived->training->payment_required = false;
        $this->assertSame(['status' => 'payment_not_required', 'label' => 'Free'], RosterFilter::badge($waived));
    }

    public function test_an_unknown_status_filter_is_ignored_rather_than_emptying_the_roster(): void
    {
        $this->enrol('ALPHA');

        $this->actingAs($this->fieldOffice())
            ->get("/admin/trainings/{$this->training->id}/roster?status=bogus")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters.status', 'all')
                ->has('registrations.data', 1)
            );
    }

    public function test_the_field_office_marks_a_proof_paid_from_the_row(): void
    {
        $pending = $this->pay($this->enrol('ALPHA'), PaymentStatus::Pending);

        $this->actingAs($this->fieldOffice())
            ->post("/admin/payments/{$pending->id}/review", [
                'decision' => 'verified',
                'or_number' => 'OR-9001',
                'or_date' => now()->toDateString(),
            ])
            ->assertSessionHasNoErrors();

        $this->assertSame(PaymentStatus::Verified, $pending->fresh()->status);
        $this->assertSame('Paid', $pending->fresh()->statusLabel());
    }

    public function test_the_field_office_cannot_decide_another_offices_proof(): void
    {
        $theirs = $this->pay($this->enrol('ZULU', $this->theirs), PaymentStatus::Pending);

        $this->actingAs($this->fieldOffice())
            ->post("/admin/payments/{$theirs->id}/review", [
                'decision' => 'verified',
                'or_number' => 'OR-9001',
                'or_date' => now()->toDateString(),
            ])
            ->assertNotFound();

        $this->assertSame(PaymentStatus::Pending, $theirs->fresh()->status);
    }

    // --- One payment for a group --------------------------------------------

    private function group(User $actor, array $ids, array $overrides = [])
    {
        return $this->actingAs($actor)->post("/admin/trainings/{$this->training->id}/payments/group", [
            'ids' => $ids,
            'amount' => 1500,
            'payment_method' => PaymentMethod::Lddap->value,
            'payment_date' => now()->toDateString(),
            'reference_number' => 'LDDAP-2026-11',
            'or_number' => 'OR-GROUP-1',
            'or_date' => now()->toDateString(),
            ...$overrides,
        ]);
    }

    public function test_one_receipt_records_a_payment_for_each_participant_in_the_group(): void
    {
        $a = $this->enrol('ALPHA');
        $b = $this->enrol('BRAVO', null, RegistrationStatus::Pending);
        $c = $this->enrol('CHARLIE');

        $this->group($this->fieldOffice(), [$a->id, $b->id, $c->id])
            ->assertSessionHasNoErrors()
            ->assertSessionHas('success', 'Recorded 3 payment(s) under OR OR-GROUP-1.');

        foreach ([$a, $b, $c] as $registration) {
            $payment = $registration->payments()->sole();
            $this->assertSame(PaymentStatus::Verified, $payment->status);
            $this->assertSame('OR-GROUP-1', $payment->or_number);
            $this->assertSame('LDDAP-2026-11', $payment->reference_number);
        }

        // Each one is a real counter payment, so a pending registration is
        // confirmed by its fee the way a single one would be.
        $this->assertSame(RegistrationStatus::Approved, $b->fresh()->status);
    }

    public function test_a_group_payment_skips_whoever_does_not_owe_and_names_them(): void
    {
        $owes = $this->enrol('ALPHA OWES');
        $paid = $this->enrol('BRAVO PAID');
        $waiting = $this->enrol('CHARLIE WAITING');
        $this->pay($paid, PaymentStatus::Verified);
        $this->pay($waiting, PaymentStatus::Pending);

        $this->group($this->fieldOffice(), [$owes->id, $paid->id, $waiting->id])
            ->assertSessionHas('success', fn (string $message) => str_contains($message, 'Recorded 1 payment(s)')
                && str_contains($message, 'BRAVO PAID (this registration has already been paid)')
                && str_contains($message, 'CHARLIE WAITING (their own proof is waiting for verification)'));

        $this->assertSame(1, $paid->payments()->count());
        $this->assertSame(PaymentStatus::Pending, $waiting->payments()->sole()->status);
        $this->assertSame(1, $owes->payments()->count());
    }

    public function test_a_group_payment_cannot_reach_another_office(): void
    {
        $mine = $this->enrol('ALPHA MINE');
        $theirs = $this->enrol('ZULU THEIRS', $this->theirs);

        $this->group($this->fieldOffice(), [$mine->id, $theirs->id])
            ->assertSessionHas('success', 'Recorded 1 payment(s) under OR OR-GROUP-1.');

        $this->assertSame(0, $theirs->payments()->count());
    }

    public function test_a_group_payment_needs_the_or_number_and_date(): void
    {
        $a = $this->enrol('ALPHA');

        $this->group($this->fieldOffice(), [$a->id], ['or_number' => null, 'or_date' => null])
            ->assertSessionHasErrors(['or_number', 'or_date']);

        $this->assertSame(0, $a->payments()->count());
    }

    public function test_management_cannot_record_a_group_payment(): void
    {
        $a = $this->enrol('ALPHA');
        $management = User::factory()->create(['role' => Role::Management, 'profile_completed_at' => now()]);

        $this->group($management, [$a->id])->assertForbidden();
    }

    // --- History ------------------------------------------------------------

    public function test_the_history_tells_the_story_of_one_fee_in_order(): void
    {
        $registration = $this->enrol('ALPHA');
        $office = $this->fieldOffice();

        $payment = PaymentService::submit($registration, [
            'amount' => 1500,
            'payment_method' => PaymentMethod::Online->value,
            'payment_date' => now()->toDateString(),
            'proof_path' => 'payment-proofs/a.png',
        ]);
        PaymentService::reject($payment, $office, 'The slip is unreadable.');
        PaymentService::resubmit($payment, [
            'amount' => 1500,
            'payment_method' => PaymentMethod::Online->value,
            'payment_date' => now()->toDateString(),
        ]);
        PaymentService::verify($payment->fresh(), $office, null, ['or_number' => 'OR-55', 'or_date' => now()->toDateString()]);

        $events = $this->actingAs($office)
            ->getJson("/admin/registrations/{$registration->id}/payment-history")
            ->assertOk()
            ->json('events');

        $this->assertSame(
            ['Proof submitted', 'Returned to participant', 'Corrected and resubmitted', 'Marked as paid'],
            array_column($events, 'label'),
        );
        $this->assertSame('The slip is unreadable.', $events[1]['detail']);
        $this->assertStringStartsWith('OR OR-55', $events[3]['detail']);
        $this->assertSame($office->name, $events[3]['by']);
    }

    public function test_a_payment_from_before_submissions_were_logged_still_has_a_first_entry(): void
    {
        $registration = $this->enrol('ALPHA');
        $this->pay($registration, PaymentStatus::Pending);

        $events = $this->actingAs($this->fieldOffice())
            ->getJson("/admin/registrations/{$registration->id}/payment-history")
            ->json('events');

        $this->assertSame(['Payment entered'], array_column($events, 'label'));
    }

    public function test_the_history_is_scoped_to_the_office(): void
    {
        $theirs = $this->enrol('ZULU', $this->theirs);
        $this->pay($theirs, PaymentStatus::Pending);

        $this->actingAs($this->fieldOffice())
            ->getJson("/admin/registrations/{$theirs->id}/payment-history")
            ->assertNotFound();

        $this->flushSession();

        $this->actingAs(User::factory()->create(['role' => Role::Management, 'profile_completed_at' => now()]))
            ->getJson("/admin/registrations/{$theirs->id}/payment-history")
            ->assertForbidden();
    }

    /*
     * ── Changing a status already accepted ────────────────────────────────
     */

    private function override(User $user, Registration $registration, string $status, ?string $reason = 'Recorded against the wrong person')
    {
        return $this->actingAs($user)
            ->from("/admin/trainings/{$this->training->id}/roster")
            ->post("/admin/registrations/{$registration->id}/payment/override", array_filter([
                'status' => $status,
                'reason' => $reason,
            ]));
    }

    private function state(Registration $registration): string
    {
        return RosterFilter::paymentState($registration->fresh(['training', 'payments']));
    }

    public function test_the_field_office_changes_paid_back_to_unpaid_and_the_receipt_is_kept_as_voided(): void
    {
        $registration = $this->enrol('ALPHA PAID');
        $payment = $this->pay($registration, PaymentStatus::Verified);
        $officer = $this->fieldOffice();

        $this->override($officer, $registration, 'unpaid')->assertSessionHasNoErrors();

        $payment->refresh();
        $this->assertSame(PaymentStatus::Voided, $payment->status);
        $this->assertSame('OR-77', $payment->or_number);
        $this->assertSame('unpaid', $this->state($registration));
        $this->assertSame(RegistrationStatus::Approved, $registration->fresh()->status);

        $log = ActivityLog::where('action', 'payment.voided')->sole();
        $this->assertSame($officer->id, $log->causer_id);
        $this->assertSame('Recorded against the wrong person', $log->properties['reason']);
        $this->assertSame('OR-77', $log->properties['or_number']);

        // The participant owes the fee again, so they are asked for it again.
        $this->actingAs($registration->user)->get('/my/payments')->assertInertia(
            fn (AssertableInertia $page) => $page->has('awaitingPayment', 1)
        );
    }

    public function test_the_field_office_changes_paid_to_a_promissory_note(): void
    {
        $registration = $this->enrol('ALPHA PAID');
        $this->pay($registration, PaymentStatus::Verified);

        $this->override($this->fieldOffice(), $registration, 'promissory')->assertSessionHasNoErrors();

        $this->assertSame('promissory', $this->state($registration));
        $this->assertSame(1, $registration->payments()->where('status', PaymentStatus::Voided)->count());
    }

    public function test_voiding_a_payment_that_cleared_a_note_falls_back_to_that_note(): void
    {
        $registration = $this->enrol('ALPHA NOTED THEN PAID');
        $this->pay($registration, PaymentStatus::Verified, PaymentMethod::Promissory);
        $this->pay($registration, PaymentStatus::Verified);

        $this->override($this->fieldOffice(), $registration, 'promissory')->assertSessionHasNoErrors();

        $this->assertSame('promissory', $this->state($registration));
        $this->assertSame(2, $registration->payments()->count());
    }

    public function test_a_status_change_needs_a_reason_and_an_accepted_payment(): void
    {
        $paid = $this->enrol('ALPHA PAID');
        $this->pay($paid, PaymentStatus::Verified);
        $unpaid = $this->enrol('BRAVO UNPAID');
        $officer = $this->fieldOffice();

        $this->override($officer, $paid, 'unpaid', null)->assertSessionHasErrors('reason');
        $this->override($officer, $unpaid, 'unpaid')->assertSessionHasErrors('status');

        $this->assertSame('paid', $this->state($paid));
    }

    public function test_a_note_cannot_be_set_where_the_training_does_not_accept_one(): void
    {
        $this->training->update(['accepts_promissory' => false]);
        $registration = $this->enrol('ALPHA PAID');
        $this->pay($registration, PaymentStatus::Verified);

        $this->override($this->fieldOffice(), $registration, 'promissory')->assertSessionHasErrors('status');

        $this->assertSame('paid', $this->state($registration));
    }

    public function test_a_payment_something_else_rests_on_cannot_be_voided(): void
    {
        $officer = $this->fieldOffice();

        $refunding = $this->enrol('ALPHA REFUNDING');
        RefundRequest::create([
            'request_code' => RefundRequest::nextRequestCode(),
            'payment_id' => $this->pay($refunding, PaymentStatus::Verified)->id,
            'amount' => 1500,
            'reason' => 'Cannot attend',
            'account_name' => 'Alpha',
            'bank_name' => 'Land Bank',
            'account_number' => '123456',
            'status' => RefundStatus::ForReview,
        ]);

        $certified = $this->enrol('BRAVO CERTIFIED', null, RegistrationStatus::Completed);
        $this->pay($certified, PaymentStatus::Verified);
        Certificate::factory()->create([
            'registration_id' => $certified->id,
            'generated_at' => now(),
            'file_path' => 'certificates/x.pdf',
        ]);

        foreach ([$refunding, $certified] as $registration) {
            $this->override($officer, $registration, 'unpaid')->assertSessionHasErrors('status');
            $this->assertSame('paid', $this->state($registration));
        }
    }

    public function test_a_status_change_stays_in_the_office_and_with_those_who_handle_payments(): void
    {
        $registration = $this->enrol('ZULU OTHER OFFICE', $this->theirs);
        $this->pay($registration, PaymentStatus::Verified);

        $this->override($this->fieldOffice(), $registration, 'unpaid')->assertNotFound();
        $this->flushSession();
        $this->override(User::factory()->create(['role' => Role::Management]), $registration, 'unpaid')->assertForbidden();

        $this->assertSame('paid', $this->state($registration));
    }

    public function test_an_accepted_promissory_note_is_never_called_paid(): void
    {
        $note = $this->pay($this->enrol('ALPHA'), PaymentStatus::Verified, PaymentMethod::Promissory);
        $cash = $this->pay($this->enrol('BRAVO'), PaymentStatus::Verified, PaymentMethod::Cash);

        $this->assertSame('Promissory Note', $note->statusLabel());
        $this->assertSame('Paid', $cash->statusLabel());
    }
}
