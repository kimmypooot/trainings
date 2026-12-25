<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Enums\Role;
use App\Enums\TrainingStatus;
use App\Models\ActivityLog;
use App\Models\Certificate;
use App\Models\LegacyCertificate;
use App\Models\Payment;
use App\Models\Profile;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Support\AnnouncementAudience;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * What TRAINS took over from OTRS before OTRS can be switched off.
 *
 *  - Certificates OTRS issued keep verifying at the address on their QR code.
 *  - A TRAINS certificate can be revoked, and says so wherever it is checked.
 *  - Announcements can be addressed by payment status, as OTRS's were.
 *  - Trainings whose last day has passed are completed nightly.
 */
class OtrsCarryOverTest extends TestCase
{
    use RefreshDatabase;

    private function admin(): User
    {
        return User::factory()->create(['role' => Role::Admin, 'profile_completed_at' => now()]);
    }

    // --- Old OTRS certificates ------------------------------------------------

    /**
     * An in-memory stand-in for the OTRS database, shaped like its tables.
     * SQLite rather than tables in the test database, because creating a
     * MySQL table commits the transaction RefreshDatabase relies on.
     */
    private function fakeOtrs(): void
    {
        config(['database.connections.otrs_fake' => [
            'driver' => 'sqlite',
            'database' => ':memory:',
            'prefix' => '',
        ]]);

        $schema = DB::connection('otrs_fake')->getSchemaBuilder();

        $schema->create('otrs_ccs_certificates', function (Blueprint $table) {
            $table->id();
            $table->string('certificate_number');
            $table->string('category')->nullable();
            $table->string('participant_name');
            $table->string('training_title');
            $table->string('venue')->nullable();
            $table->date('start_date')->nullable();
            $table->date('end_date')->nullable();
            $table->integer('no_hrs')->nullable();
            $table->string('qr_code_data')->nullable();
            $table->string('verification_token')->nullable();
            $table->string('status');
            $table->dateTime('issued_at');
        });

        $schema->create('otrs_participants', function (Blueprint $table) {
            $table->id();
            $table->string('fname');
            $table->string('mname')->nullable();
            $table->string('lname');
            $table->string('suffix')->nullable();
        });

        $schema->create('otrs_trainings', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('location')->nullable();
            $table->date('start_date');
            $table->date('end_date');
            $table->integer('no_hrs')->default(0);
        });

        $schema->create('otrs_certificates', function (Blueprint $table) {
            $table->id();
            $table->integer('participant_id');
            $table->integer('training_id');
            // Null on an Appearance.
            $table->string('certificate_number')->nullable();
            $table->string('cert_type')->nullable();
            $table->string('qr_code_data')->nullable();
            $table->string('status');
            $table->dateTime('issued_at');
        });

        $otrs = DB::connection('otrs_fake');

        $otrs->table('otrs_ccs_certificates')->insert([
            [
                'certificate_number' => 'CERT-2026-000101',
                'category' => 'completion',
                'participant_name' => 'Juan D. Dela Cruz',
                'training_title' => 'Records Management',
                'venue' => 'Tacloban City',
                'start_date' => '2026-03-02',
                'end_date' => '2026-03-04',
                'no_hrs' => 24,
                'qr_code_data' => 'https://otrs.cscro8.com/verify-certificate.php?token='.str_repeat('a', 64),
                'verification_token' => str_repeat('a', 64),
                'status' => 'active',
                'issued_at' => '2026-03-05 09:00:00',
            ],
            [
                'certificate_number' => 'CERT-2026-000102',
                'category' => 'completion',
                'participant_name' => 'Maria S. Santos',
                'training_title' => 'Records Management',
                'venue' => 'Tacloban City',
                'start_date' => '2026-03-02',
                'end_date' => '2026-03-04',
                'no_hrs' => 24,
                'qr_code_data' => null,
                'verification_token' => str_repeat('b', 64),
                'status' => 'voided',
                'issued_at' => '2026-03-05 09:00:00',
            ],
        ]);

        // An older certificate that never reached the repository, with the
        // older style of QR address.
        $otrs->table('otrs_participants')->insert(['id' => 7, 'fname' => 'PEDRO', 'mname' => 'REYES', 'lname' => 'GARCIA', 'suffix' => 'JR.']);
        $otrs->table('otrs_trainings')->insert(['id' => 3, 'name' => 'Customer Service', 'location' => 'Ormoc City', 'start_date' => '2025-06-10', 'end_date' => '2025-06-10', 'no_hrs' => 8]);
        $otrs->table('otrs_certificates')->insert([
            'participant_id' => 7,
            'training_id' => 3,
            'certificate_number' => 'CERT-2025-000009',
            'cert_type' => 'Completion',
            'qr_code_data' => 'https://otrs.cscro8.com/verify-certificate.php?cert=CERT-2025-000009&v=1',
            'status' => 'active',
            'issued_at' => '2025-06-11 10:00:00',
        ]);
    }

    public function test_otrs_certificates_are_imported_once_however_often_it_runs(): void
    {
        $this->fakeOtrs();

        $this->artisan('tims:import-otrs-certificates', ['--connection' => 'otrs_fake', '--dry-run' => true])
            ->expectsOutputToContain('3 certificate(s) would be imported (1 revoked)')
            ->assertSuccessful();

        $this->assertSame(0, LegacyCertificate::count());

        $this->artisan('tims:import-otrs-certificates', ['--connection' => 'otrs_fake'])->assertSuccessful();
        $this->artisan('tims:import-otrs-certificates', ['--connection' => 'otrs_fake'])
            ->expectsOutputToContain('3 certificate(s) imported: 0 new, 3 updated')
            ->assertSuccessful();

        $this->assertSame(3, LegacyCertificate::count());

        $old = LegacyCertificate::where('certificate_number', 'CERT-2025-000009')->sole();
        $this->assertSame('PEDRO R. GARCIA JR.', $old->participant_name);
        $this->assertSame('Customer Service', $old->training_title);
        $this->assertSame(8, $old->hours);
        $this->assertSame('valid', $old->status);
    }

    public function test_unnumbered_appearances_are_left_out_of_the_import(): void
    {
        $this->fakeOtrs();
        DB::connection('otrs_fake')->table('otrs_certificates')->insert([
            'participant_id' => 7, 'training_id' => 3, 'certificate_number' => null, 'cert_type' => 'Appearance',
            'qr_code_data' => null, 'status' => 'active', 'issued_at' => '2025-06-11 10:00:00',
        ]);

        $this->artisan('tims:import-otrs-certificates', ['--connection' => 'otrs_fake'])
            ->expectsOutputToContain('1 unnumbered')
            ->assertSuccessful();

        $this->assertSame(3, LegacyCertificate::count());
    }

    public function test_the_qr_code_otrs_printed_still_verifies(): void
    {
        $this->fakeOtrs();
        $this->artisan('tims:import-otrs-certificates', ['--connection' => 'otrs_fake'])->assertSuccessful();

        $this->get('/verify-certificate.php?token='.str_repeat('a', 64))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Certificates/Verify')
                ->where('certificate.number', 'CERT-2026-000101')
                ->where('certificate.participant', 'Juan D. Dela Cruz')
                ->where('certificate.duration_days', 3)
                ->where('certificate.legacy', true)
                ->where('certificate.revoked', null)
            );

        // The older address shape, parameters in any order.
        $this->get('/verify-certificate.php?v=1&cert=CERT-2025-000009')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('certificate.number', 'CERT-2025-000009'));

        $this->assertSame(1, LegacyCertificate::where('certificate_number', 'CERT-2026-000101')->value('verification_count'));
    }

    public function test_a_certificate_otrs_voided_verifies_as_revoked(): void
    {
        $this->fakeOtrs();
        $this->artisan('tims:import-otrs-certificates', ['--connection' => 'otrs_fake'])->assertSuccessful();

        $this->get('/verify-certificate.php?token='.str_repeat('b', 64))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('certificate.number', 'CERT-2026-000102')
                ->where('certificate.revoked', ['at' => null])
            );
    }

    public function test_an_unknown_or_empty_legacy_link_is_not_found(): void
    {
        $this->fakeOtrs();
        $this->artisan('tims:import-otrs-certificates', ['--connection' => 'otrs_fake'])->assertSuccessful();

        $this->get('/verify-certificate.php?token='.str_repeat('z', 64))->assertNotFound();
        $this->get('/verify-certificate.php')->assertNotFound();
        $this->get('/verify-certificate.php?cert=CERT-2025-000009')->assertNotFound();
    }

    // --- Revoking a TRAINS certificate -----------------------------------------

    private function released(): Certificate
    {
        Storage::fake('local');
        $certificate = Certificate::factory()->released()->create();
        Storage::disk('local')->put($certificate->file_path, 'pdf');

        return $certificate;
    }

    public function test_hrd_revokes_a_certificate_and_every_screen_says_so(): void
    {
        $certificate = $this->released();
        $admin = $this->admin();

        $this->actingAs($admin)
            ->post("/admin/certificates/{$certificate->id}/revoke", ['reason' => 'Completion recorded in error.'])
            ->assertSessionHasNoErrors();

        $certificate->refresh();
        $this->assertTrue($certificate->isRevoked());
        $this->assertSame($admin->id, $certificate->revoked_by);
        $this->assertTrue(ActivityLog::where('action', 'certificate.revoked')->exists());

        // The public page still finds it, and says it is no longer valid —
        // without the office's reason.
        $this->flushSession();
        auth()->logout();
        $this->get("/verify/{$certificate->verification_code}")
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('certificate.revoked.at', $certificate->revoked_at->format('d F Y'))
                ->missing('certificate.revoked.reason')
            );

        // The participant can no longer download it, and staff cannot re-send it.
        $certificate->user->forceFill(['profile_completed_at' => now()])->save();
        Profile::factory()->for($certificate->user)->create();

        $this->actingAs($certificate->user->refresh())
            ->get("/my/certificates/{$certificate->id}/download")
            ->assertNotFound();

        $this->flushSession();
        $this->actingAs($admin)
            ->post("/admin/certificates/{$certificate->id}/resend")
            ->assertNotFound();
    }

    public function test_revoking_is_hrds_and_needs_a_reason(): void
    {
        $certificate = $this->released();

        $this->actingAs($this->admin())
            ->post("/admin/certificates/{$certificate->id}/revoke", ['reason' => ''])
            ->assertSessionHasErrors('reason');

        $this->flushSession();

        $fieldOffice = User::factory()->create([
            'role' => Role::FieldOffice,
            'field_office_id' => $certificate->user->profile?->field_office_id,
            'profile_completed_at' => now(),
        ]);

        $this->actingAs($fieldOffice)
            ->post("/admin/certificates/{$certificate->id}/revoke", ['reason' => 'Should not be allowed.'])
            ->assertForbidden();

        $this->assertFalse($certificate->fresh()->isRevoked());
    }

    public function test_a_certificate_cannot_be_revoked_twice(): void
    {
        $certificate = $this->released();
        $admin = $this->admin();

        $this->actingAs($admin)->post("/admin/certificates/{$certificate->id}/revoke", ['reason' => 'First time.']);
        $this->actingAs($admin)
            ->post("/admin/certificates/{$certificate->id}/revoke", ['reason' => 'Second time.'])
            ->assertSessionHasErrors('certificate');

        $this->assertSame('First time.', $certificate->fresh()->revocation_reason);
    }

    // --- Announcements by payment status --------------------------------------

    public function test_an_announcement_can_go_to_paid_and_promissory_only(): void
    {
        $training = Training::factory()->create(['payment_required' => true, 'payment_amount' => 1500]);

        $enrol = function (string $name) use ($training): Registration {
            $user = User::factory()->create(['name' => $name, 'profile_completed_at' => now()]);
            Profile::factory()->for($user)->create();

            return Registration::factory()->create([
                'user_id' => $user->id,
                'training_id' => $training->id,
                'status' => RegistrationStatus::Approved,
            ]);
        };

        $pay = fn (Registration $r, PaymentStatus $status, PaymentMethod $method) => Payment::factory()->create([
            'registration_id' => $r->id, 'user_id' => $r->user_id, 'training_id' => $r->training_id,
            'status' => $status, 'payment_method' => $method,
        ]);

        $paid = $enrol('PAID');
        $noted = $enrol('NOTED');
        $waiting = $enrol('WAITING');
        $enrol('UNPAID');
        $pay($paid, PaymentStatus::Verified, PaymentMethod::Cash);
        $pay($noted, PaymentStatus::Verified, PaymentMethod::Promissory);
        $pay($waiting, PaymentStatus::Pending, PaymentMethod::Online);

        $names = fn (array $payments) => AnnouncementAudience::query([
            'training_id' => $training->id,
            'statuses' => ['approved'],
            'payments' => $payments,
        ])->get()->map(fn (Registration $r) => $r->user->name)->sort()->values()->all();

        // What OTRS sent the meeting link to.
        $this->assertSame(['NOTED', 'PAID'], $names(['paid', 'promissory']));
        $this->assertSame(['UNPAID'], $names(['unpaid']));
        $this->assertSame(['WAITING'], $names(['for-verification']));
        // None picked means everyone, as with sector and region.
        $this->assertCount(4, $names([]));
    }

    public function test_an_unknown_payment_audience_is_refused(): void
    {
        $this->actingAs($this->admin())
            ->post('/admin/emails', [
                'statuses' => ['approved'],
                'payments' => ['everyone-who-owes-me'],
                'subject' => 'Hello',
                'message' => 'Hello',
            ])
            ->assertSessionHasErrors('payments.0');
    }

    // --- Ended trainings -----------------------------------------------------

    public function test_trainings_whose_last_day_has_passed_are_completed_and_nothing_else(): void
    {
        $ended = Training::factory()->create([
            'status' => TrainingStatus::Published,
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->subDays(3),
        ]);
        $closed = Training::factory()->create([
            'status' => TrainingStatus::Closed,
            'starts_at' => now()->subDays(3),
            'ends_at' => now()->subDays(2),
        ]);
        $lastDayToday = Training::factory()->create([
            'status' => TrainingStatus::Published,
            'starts_at' => now()->startOfDay()->addHours(8),
            'ends_at' => now()->startOfDay()->addHours(17),
        ]);
        $draft = Training::factory()->create([
            'status' => TrainingStatus::Draft,
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->subDays(3),
        ]);
        $cancelled = Training::factory()->create([
            'status' => TrainingStatus::Cancelled,
            'starts_at' => now()->subDays(5),
            'ends_at' => now()->subDays(3),
        ]);

        $registration = Registration::factory()->create([
            'training_id' => $ended->id,
            'status' => RegistrationStatus::Approved,
        ]);

        $this->artisan('tims:complete-ended-trainings', ['--dry-run' => true])
            ->expectsOutputToContain('2 training(s) would be completed')
            ->assertSuccessful();
        $this->assertSame(TrainingStatus::Published, $ended->fresh()->status);

        $this->artisan('tims:complete-ended-trainings')->assertSuccessful();

        $this->assertSame(TrainingStatus::Completed, $ended->fresh()->status);
        $this->assertSame(TrainingStatus::Completed, $closed->fresh()->status);
        $this->assertSame(TrainingStatus::Published, $lastDayToday->fresh()->status);
        $this->assertSame(TrainingStatus::Draft, $draft->fresh()->status);
        $this->assertSame(TrainingStatus::Cancelled, $cancelled->fresh()->status);

        // The training's status only — nobody's registration is decided for them.
        $this->assertSame(RegistrationStatus::Approved, $registration->fresh()->status);
        $this->assertSame(2, ActivityLog::where('action', 'training.completed')->count());
    }
}
