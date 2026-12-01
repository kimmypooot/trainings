<?php

namespace Tests\Feature;

use App\Enums\AgencyRequestStatus;
use App\Enums\RegistrationStatus;
use App\Models\AgencyRequest;
use App\Models\Certificate;
use App\Models\FieldOffice;
use App\Models\Payment;
use App\Models\Profile;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

class ImisSummaryTest extends TestCase
{
    use RefreshDatabase;

    public function test_the_feed_is_off_without_a_key_and_refuses_a_wrong_one(): void
    {
        config(['services.imis.feed_key' => null]);
        $this->getJson('/api/imis/summary')->assertNotFound();

        config(['services.imis.feed_key' => 'secret']);
        $this->getJson('/api/imis/summary', ['Authorization' => 'Bearer wrong'])->assertUnauthorized();
    }

    private function participant(FieldOffice $office): User
    {
        $user = User::factory()->create();
        Profile::factory()->create(['user_id' => $user->id, 'field_office_id' => $office->id]);

        return $user;
    }

    public function test_the_feed_reports_totals_in_the_imis_format(): void
    {
        Carbon::setTestNow('2026-10-08 09:00:00');
        config(['services.imis.feed_key' => 'secret']);

        $leyte = FieldOffice::factory()->create(['name' => 'Leyte I']);
        $samar = FieldOffice::factory()->create(['name' => 'Samar']);

        $userA = $this->participant($leyte);
        $userB = $this->participant($leyte);
        $userC = $this->participant($samar);
        $userD = $this->participant($samar);

        $training = Training::factory()->create(['title' => 'Supervisory Course', 'starts_at' => '2026-10-20']);
        Training::factory()->draft()->create();

        $regA = Registration::factory()->approved()->create(['user_id' => $userA->id, 'training_id' => $training->id]);
        $regB = Registration::factory()->create(['user_id' => $userB->id, 'training_id' => $training->id, 'status' => RegistrationStatus::Pending]);
        Registration::factory()->create(['user_id' => $userC->id, 'training_id' => $training->id, 'status' => RegistrationStatus::Waitlisted]);
        // Last month: must not count toward this month's figures.
        Registration::factory()->approved()->create(['user_id' => $userD->id, 'training_id' => $training->id, 'created_at' => '2026-09-15']);

        Payment::factory()->create(['registration_id' => $regA->id, 'amount' => 1500]);
        Payment::factory()->verified()->create(['registration_id' => $regB->id, 'amount' => 2000]);
        // Last month: must not count toward this month's verified total.
        Payment::factory()->verified()->create(['registration_id' => $regA->id, 'amount' => 500, 'verified_at' => '2026-09-01']);

        Certificate::factory()->released()->create(['registration_id' => $regA->id]);
        // Last year: must not count toward this year's total.
        Certificate::factory()->released()->create(['registration_id' => $regB->id, 'generated_at' => '2025-01-01']);

        AgencyRequest::create([
            'request_code' => 'AGR-2026-001', 'requested_by' => $userA->id, 'agency_name' => 'DepEd Division Office',
            'training_title' => 'Records Management', 'proposed_start' => '2026-11-01', 'proposed_end' => '2026-11-02',
            'proposed_venue' => 'Tacloban', 'status' => AgencyRequestStatus::Pending,
        ]);
        AgencyRequest::create([
            'request_code' => 'AGR-2026-002', 'requested_by' => $userB->id, 'agency_name' => 'DOH Regional Office',
            'training_title' => 'Customer Service', 'proposed_start' => '2026-11-05', 'proposed_end' => '2026-11-06',
            'proposed_venue' => 'Ormoc', 'status' => AgencyRequestStatus::Completed,
        ]);

        $response = $this->getJson('/api/imis/summary', ['Authorization' => 'Bearer secret'])
            ->assertOk()
            ->assertJsonPath('version', 1);

        $metrics = collect($response->json('metrics'))->keyBy('key');

        $this->assertSame(1, $metrics['trainings.scheduled']['value']);
        $this->assertStringContainsString('Supervisory Course', $metrics['trainings.scheduled']['note']);

        $this->assertSame(3, $metrics['registrations.month']['value']);
        $this->assertSame(
            ['Pending Approval' => 1, 'Approved' => 1, 'Waitlisted' => 1, 'Rejected' => 0, 'Cancelled' => 0, 'Completed' => 0],
            collect($metrics['registrations.month']['breakdown'])->pluck('value', 'label')->all(),
        );

        $this->assertSame(3, $metrics['participants.month_by_office']['value']);
        $this->assertSame(
            ['Leyte I' => 2, 'Samar' => 1],
            collect($metrics['participants.month_by_office']['breakdown'])->pluck('value', 'label')->all(),
        );

        $this->assertSame(1, $metrics['certificates.issued_year']['value']);
        $this->assertSame(1, $metrics['payments.pending']['value']);
        $this->assertEqualsWithDelta(2000.0, $metrics['payments.verified_month']['value'], 0.001);
        $this->assertSame(1, $metrics['agency_requests.awaiting']['value']);
    }
}
