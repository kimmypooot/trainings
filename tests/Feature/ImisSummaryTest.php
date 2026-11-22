<?php

namespace Tests\Feature;

use App\Models\FieldOffice;
use App\Models\Payment;
use App\Models\Profile;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Carbon;
use Tests\TestCase;

/**
 * The IMIS Executive Dashboard feed (new-imis docs/executive-feed.md):
 * off without a key, refused with a wrong one, totals only otherwise.
 */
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

    public function test_the_feed_reports_totals_in_the_imis_format(): void
    {
        Carbon::setTestNow('2026-10-08 09:00:00');
        config(['services.imis.feed_key' => 'secret']);

        $office = FieldOffice::factory()->create(['name' => 'Leyte FO']);
        $participant = User::factory()->create();
        Profile::factory()->for($participant)->create(['field_office_id' => $office->id]);

        $upcoming = Training::factory()->create(['title' => 'Basic Customer Service', 'starts_at' => '2026-10-20 08:00:00']);
        Training::factory()->create(['starts_at' => '2026-09-01 08:00:00']);
        Training::factory()->draft()->create(['starts_at' => '2026-11-01 08:00:00']);

        $pending = Registration::factory()->for($participant)->for($upcoming)->create();
        $approved = Registration::factory()->approved()->for($upcoming)->create();
        Registration::factory()->for($upcoming)->create(['created_at' => '2026-09-15 08:00:00']);

        Payment::factory()->create(['registration_id' => $pending->id]);
        Payment::factory()->verified()->create(['registration_id' => $approved->id, 'amount' => 1500, 'verified_at' => '2026-10-05 10:00:00']);

        $response = $this->getJson('/api/imis/summary', ['Authorization' => 'Bearer secret'])
            ->assertOk()
            ->assertJsonPath('version', 1);

        $metrics = collect($response->json('metrics'))->keyBy('key');

        $this->assertSame(1, $metrics['trainings.scheduled']['value']);
        $this->assertSame('Next: Basic Customer Service, Oct 20, 2026', $metrics['trainings.scheduled']['note']);
        $this->assertSame(2, $metrics['registrations.month']['value']);
        $this->assertSame('October 2026', $metrics['registrations.month']['period']);
        $this->assertContains(['label' => 'Leyte FO', 'value' => 1], $metrics['participants.month_by_office']['breakdown']);
        $this->assertSame(1, $metrics['payments.pending']['value']);
        $this->assertEquals(1500, $metrics['payments.verified_month']['value']);
        $this->assertSame('peso', $metrics['payments.verified_month']['unit']);
        $this->assertStringNotContainsString($participant->email, $response->getContent());
    }
}
