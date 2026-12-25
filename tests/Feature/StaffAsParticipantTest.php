<?php

namespace Tests\Feature;

use App\Enums\AttendanceStatus;
use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Enums\RequestStatus;
use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\Agency;
use App\Models\Attendance;
use App\Models\CancellationRequest;
use App\Models\FieldOffice;
use App\Models\Payment;
use App\Models\Profile;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Support\AttendanceService;
use App\Support\CancellationRequestService;
use App\Support\CertificateService;
use App\Support\ImisProfile;
use App\Support\OwnRecord;
use App\Support\PaymentService;
use App\Support\ProfileService;
use App\Support\RegistrationService;
use App\Support\RosterFilter;
use App\Support\WalkInService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

/**
 * CSC employees take trainings too: the participant view, no fee, and nobody
 * deciding on their own record.
 */
class StaffAsParticipantTest extends TestCase
{
    use RefreshDatabase;

    private function staff(Role $role = Role::Admin, bool $withProfile = true): User
    {
        $user = User::factory()->create(['role' => $role, 'profile_completed_at' => $withProfile ? now() : null]);

        if ($withProfile) {
            Profile::factory()->for($user)->create(['salary_grade' => '18']);
        }

        return $user;
    }

    private function paidTraining(array $attributes = []): Training
    {
        return Training::factory()->create([
            'payment_required' => true, 'payment_amount' => 1500, 'accepts_promissory' => true,
            'is_supervisory' => false, 'capacity' => 30, ...$attributes,
        ]);
    }

    public function test_the_participant_view_opens_and_any_staff_page_closes_it(): void
    {
        $this->actingAs($this->staff());

        $this->post(route('admin.participant-view'))->assertRedirect(route('dashboard'));
        $this->get(route('dashboard'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.user.participant_view', true)->where('auth.user.role', 'admin'));

        $this->get(route('admin.dashboard'))->assertOk()
            ->assertInertia(fn ($page) => $page->where('auth.user.participant_view', false));
    }

    /** @param  array<string, mixed>  $imis */
    private function imisAnswers(array $imis): void
    {
        config(['services.imis.directory_url' => 'https://imis.test/employees', 'services.imis.directory_token' => 'token']);
        Http::fake(['https://imis.test/employees/7/profile' => Http::response(['data' => ['id' => 7, ...$imis]])]);
    }

    public function test_an_employees_profile_form_starts_from_imis_and_saves_nothing_by_itself(): void
    {
        config(['office.name' => 'Civil Service Commission Regional Office VIII', 'office.address' => 'Palo, Leyte']);
        $agency = Agency::factory()->create(['name' => 'Civil Service Commission - Regional Office VIII']);
        $this->imisAnswers([
            'first_name' => 'Ana', 'last_name' => 'Abad', 'name_extension' => 'Jr.', 'birthday' => '1990-02-03', 'sex' => 'Female',
            'is_pwd' => null, 'civil_status' => 'married', 'mobile_no' => '+63 917 123 4567', 'city' => 'TACLOBAN CITY', 'province' => 'LEYTE',
            'position' => 'HR Specialist II', 'employment_status' => 'permanent', 'salary_grade' => 16, 'position_level' => 'second',
            'heads_office' => false, 'office_code' => 'HRD', 'office_type' => 'regional_support_unit',
        ]);
        $user = $this->staff(withProfile: false);
        $user->forceFill(['imis_user_id' => 7])->save();

        $prefill = $this->actingAs($user)->get(route('profile.complete'))->assertOk()->inertiaProps('prefill');

        $this->assertEquals([
            'first_name' => 'Ana', 'last_name' => 'Abad', 'suffix' => 'JR.', 'date_of_birth' => '1990-02-03', 'sex' => 'Female',
            'civil_status' => 'Married', 'mobile_number' => '09171234567', 'position_title' => 'HR Specialist II',
            'salary_grade' => 'SG 16', 'employment_status' => 'Permanent', 'organization_address' => 'Palo, Leyte',
            'agency_id' => $agency->id, 'organization_name' => $agency->name, 'sector' => $agency->sector, 'field_office_id' => $agency->field_office_id,
            'region' => 'Region VIII (Eastern Visayas)', 'province' => 'City of Tacloban', 'city_municipality' => 'City of Tacloban',
        ], array_filter((array) $prefill, filled(...)) + ['field_office_id' => $agency->field_office_id]);
        $this->assertNull($user->fresh()->profile);
    }

    public function test_the_profile_form_still_opens_when_imis_has_nothing_or_is_down(): void
    {
        $user = $this->staff(withProfile: false);
        $user->forceFill(['imis_user_id' => 7])->save();
        config(['services.imis.directory_url' => 'https://imis.test/employees', 'services.imis.directory_token' => 'token']);
        Http::fake(['*' => Http::sequence()->push([], 404)->pushFailedConnection()]);

        foreach ([1, 2] as $ignored) {
            $this->actingAs($user)->get(route('profile.complete'))->assertOk()
                ->assertInertia(fn ($page) => $page->where('prefill', []));
        }
    }

    public function test_a_promotion_in_imis_reaches_a_saved_profile_and_leaves_personal_details_alone(): void
    {
        $user = $this->staff();
        $user->forceFill(['imis_user_id' => 7])->save();
        $user->profile->update([
            'position_title' => 'CLERK', 'salary_grade' => 'SG 6', 'position_level' => '1st Level',
            'employment_status' => 'Temporary', 'mobile_number' => '09990000000',
        ]);
        $this->imisAnswers([
            'position' => 'HR Specialist II', 'salary_grade' => 16, 'position_level' => 'second', 'employment_status' => null,
            'mobile_no' => '09171234567',
        ]);

        ImisProfile::refreshPost($user);
        ImisProfile::refreshPost($user->fresh());

        $profile = $user->profile->fresh();
        $this->assertSame(['HR SPECIALIST II', 'SG 16'], [$profile->position_title, $profile->salary_grade]);
        // IMIS cannot say which second level it is, and holds no status: both stay as they were.
        $this->assertSame(['1st Level', 'Temporary', '09990000000'], [$profile->position_level, $profile->employment_status, $profile->mobile_number]);

        // One entry, for the change and not for the sign-in after it, without the grade's value.
        $log = ActivityLog::where('action', 'participant.profile_updated')->sole();
        $this->assertEqualsCanonicalizing(['position_title', 'salary_grade'], $log->properties['changed']);
        $this->assertStringNotContainsString('SG 16', json_encode($log->properties));
    }

    public function test_only_an_employee_linked_to_imis_is_looked_up(): void
    {
        $this->imisAnswers(['first_name' => 'Ana']);

        $this->actingAs(User::factory()->create(['profile_completed_at' => null]))->get(route('profile.complete'))->assertOk();

        Http::assertNotSent(fn ($request) => str_contains($request->url(), 'imis.test'));
    }

    public function test_the_participant_view_asks_for_a_profile_first(): void
    {
        $this->actingAs($this->staff(withProfile: false));

        $this->post(route('admin.participant-view'));

        $this->get(route('dashboard'))->assertRedirect(route('profile.complete'));
    }

    public function test_a_participant_cannot_switch(): void
    {
        $this->actingAs($this->staff(Role::Participant))->post(route('admin.participant-view'))->assertForbidden();
    }

    public function test_staff_without_a_profile_cannot_register(): void
    {
        $training = $this->paidTraining();

        $this->actingAs($this->staff(withProfile: false))
            ->post(route('registrations.store', $training), ['charge_to' => 'personal'])
            ->assertSessionHasErrors('registration');

        $this->assertDatabaseCount('registrations', 0);
    }

    public function test_an_employee_owes_nothing_and_has_the_slot_at_once(): void
    {
        $training = $this->paidTraining();
        $staff = $this->staff();

        $this->actingAs($staff)
            ->get(route('trainings.show', $training->slug))
            ->assertInertia(fn ($page) => $page->where('training.payment_required', false)
                ->where('training.payment_amount', null)->where('training.fee_waived', true));

        $this->post(route('registrations.store', $training), ['charge_to' => 'personal'])->assertSessionHasNoErrors();

        $registration = Registration::sole();
        $this->assertSame(RegistrationStatus::Approved, $registration->status);
        $this->assertFalse($registration->feeApplies());
        $this->assertTrue($registration->hasClearedFee());
        $this->assertTrue($registration->mayViewMeetingLink());
        $this->assertSame(0, Registration::awaitingPayment()->count());
        $this->assertSame(1, Registration::feeCleared()->count());
        $this->assertSame(1, Registration::feeSettled()->count());
        $this->assertSame('not-required', RosterFilter::paymentState($registration));
        $this->post(route('payments.store', $registration))->assertNotFound();

        RegistrationService::review($registration, RegistrationStatus::Approved, $this->staff());
        $this->assertTrue($registration->refresh()->mayViewMeetingLink());
    }

    public function test_only_imis_makes_someone_an_employee(): void
    {
        $training = $this->paidTraining();
        $claims = $this->staff(Role::Participant);
        $claims->profile->update(['organization_name' => 'Civil Service Commission - Regional Office VIII']);
        $employee = $this->staff(Role::Participant);
        $employee->forceFill(['imis_user_id' => 99])->save();

        $this->assertTrue(RegistrationService::register($claims, $training)->feeApplies());
        $this->assertFalse(RegistrationService::register($employee, $training)->feeApplies());
    }

    public function test_the_breakdown_counts_a_waived_fee_as_free(): void
    {
        $training = $this->paidTraining();
        RegistrationService::register($this->staff(), $training);
        RegistrationService::register($this->staff(Role::Participant), $training);
        $viewer = $this->staff(Role::Management);

        $this->actingAs($viewer)->get(route('admin.trainings.breakdown'))
            ->assertInertia(fn ($page) => $page->where('totals.free', 1)->where('totals.unpaid', 1)->where('totals.total', 2));
        $this->get(route('admin.trainings.roster', $training))
            ->assertInertia(fn ($page) => $page->where('counts.status.approved', 1)->missing('counts.status.not-required')->where('counts.status.pending', 1));
    }

    public function test_an_employee_walking_in_is_let_in_without_a_note(): void
    {
        $training = $this->paidTraining(['accepts_walk_ins' => true, 'starts_at' => now()->startOfDay()->addHours(8), 'ends_at' => now()->endOfDay()]);

        $result = WalkInService::admit($this->staff(), $training, $this->staff());

        $this->assertTrue($result['checked_in']);
        $this->assertDatabaseCount('payments', 0);
    }

    public function test_nobody_decides_on_their_own_record(): void
    {
        $staff = $this->staff(Role::SuperAdmin);
        $training = $this->paidTraining(['starts_at' => now()->startOfDay()->addHours(8), 'ends_at' => now()->endOfDay()]);
        $own = Registration::factory()->for($training)->for($staff)->create(['status' => RegistrationStatus::Approved]);
        $payment = Payment::factory()->create([
            'registration_id' => $own->id, 'user_id' => $staff->id, 'training_id' => $training->id, 'status' => PaymentStatus::Pending,
        ]);
        $withdrawal = CancellationRequest::factory()->create(['registration_id' => $own->id]);

        $decisions = [
            'approve' => fn () => RegistrationService::review($own, RegistrationStatus::Approved, $staff),
            'cancel' => fn () => RegistrationService::cancel($own, $staff, 'A long enough reason'),
            'verify a payment' => fn () => PaymentService::verify($payment, $staff),
            'take a payment' => fn () => PaymentService::recordAtCounter($own, $staff, ['amount' => 1500, 'payment_method' => 'cash', 'payment_date' => now()]),
            'override a payment' => fn () => PaymentService::override($own, 'unpaid', $staff, 'A long enough reason'),
            'check in' => fn () => AttendanceService::checkIn($own, $staff),
            'mark present' => fn () => AttendanceService::mark($own, 1, AttendanceStatus::Present, $staff),
            'release a certificate' => fn () => CertificateService::release($own, $staff),
            'review a withdrawal' => fn () => CancellationRequestService::review($withdrawal, RequestStatus::Approved, $staff),
            'walk in' => fn () => WalkInService::admit($staff, $training, $staff),
        ];

        foreach ($decisions as $name => $decide) {
            try {
                $decide();
                $this->fail("Staff could {$name} on their own record.");
            } catch (ValidationException $e) {
                $this->assertSame(OwnRecord::MESSAGE, $e->validator->errors()->first(), $name);
            }
        }

        $this->assertSame(RegistrationStatus::Approved, $own->refresh()->status);
        $this->assertDatabaseCount(Attendance::class, 0);
    }

    public function test_completing_from_the_roster_skips_their_own_row(): void
    {
        $staff = $this->staff();
        $training = Training::factory()->create(['starts_at' => now()->subDay(), 'ends_at' => now()->subHours(3)]);
        $own = Registration::factory()->for($training)->for($staff)->create(['status' => RegistrationStatus::Approved]);
        $pending = Registration::factory()->for(Training::factory())->for($staff)->create();

        $this->actingAs($staff);
        $this->post(route('admin.registrations.complete', $own), ['force' => true, 'remarks' => 'Scanner was down'])
            ->assertSessionHasErrors('registration');
        $this->post(route('admin.registrations.bulk', $pending->training), ['action' => 'approved', 'ids' => [$pending->id]])
            ->assertSessionHasNoErrors();

        $this->assertSame(RegistrationStatus::Approved, $own->refresh()->status);
        $this->assertSame(RegistrationStatus::Pending, $pending->refresh()->status);
    }

    public function test_registered_staff_are_in_the_directory_but_their_account_is_not_editable_there(): void
    {
        $office = FieldOffice::factory()->create();
        $hrd = $this->staff();
        $hrd->profile->update(['field_office_id' => $office->id]);
        $officer = User::factory()->create(['role' => Role::FieldOffice, 'field_office_id' => $office->id]);
        $this->actingAs($officer);

        $this->get(route('admin.participants.show', $hrd))->assertNotFound();

        Registration::factory()->for(Training::factory())->for($hrd)->create();

        $this->get(route('admin.participants.index'))
            ->assertInertia(fn ($page) => $page->has('participants.data', 1)->where('participants.data.0.is_staff', true));
        $this->get(route('admin.participants.show', $hrd))
            ->assertInertia(fn ($page) => $page->where('can.manage', false));
        $this->post(route('admin.participants.toggle', $hrd))->assertNotFound();
        $this->get(route('admin.participants.edit', $hrd))->assertNotFound();
        $this->assertTrue($hrd->refresh()->is_active);
    }

    public function test_an_employees_name_stays_the_one_imis_gave(): void
    {
        $staff = $this->staff(withProfile: false);
        $name = $staff->name;
        $profile = Profile::factory()->make()->only(['first_name', 'last_name']);

        ProfileService::save($staff, [
            ...Profile::factory()->make()->getAttributes(), ...$profile, 'is_pwd' => 'No',
        ], recordConsent: true);

        $this->assertSame($name, $staff->refresh()->name);
    }
}
