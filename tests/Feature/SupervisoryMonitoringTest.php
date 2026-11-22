<?php

namespace Tests\Feature;

use App\Enums\Curriculum;
use App\Enums\RegistrationStatus;
use App\Enums\Role;
use App\Models\FieldOffice;
use App\Models\Profile;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia as Assert;
use Tests\TestCase;

/**
 * The supervisory and leadership monitoring register: who counts, which runs
 * count, and that a field office sees only its own people — on the page and
 * in the export.
 */
class SupervisoryMonitoringTest extends TestCase
{
    use RefreshDatabase;

    private FieldOffice $officeA;

    private FieldOffice $officeB;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->officeA, $this->officeB] = FieldOffice::active()->orderBy('id')->take(2)->get()->all();
    }

    private function staff(Role $role = Role::Admin, ?FieldOffice $office = null): User
    {
        return User::factory()->create([
            'role' => $role,
            'profile_completed_at' => now(),
            'field_office_id' => $office?->getKey(),
        ]);
    }

    private function participant(string $name, ?FieldOffice $office = null): User
    {
        $user = User::factory()->create(['name' => $name, 'profile_completed_at' => now()]);
        Profile::factory()->for($user)->create(['field_office_id' => ($office ?? $this->officeA)->getKey()]);

        return $user->refresh();
    }

    private function sdc(array $attributes = []): Training
    {
        return Training::factory()->create([
            'is_supervisory' => true,
            'category' => Curriculum::LeadershipAndManagement->value,
            ...$attributes,
        ]);
    }

    private function leadership(array $attributes = []): Training
    {
        return Training::factory()->create([
            'is_supervisory' => false,
            'category' => Curriculum::LeadershipAndManagement->value,
            ...$attributes,
        ]);
    }

    private function technical(): Training
    {
        return Training::factory()->create(['is_supervisory' => false, 'category' => Curriculum::Technical->value]);
    }

    private function attended(User $user, Training $training): Registration
    {
        return Registration::factory()->for($user)->for($training)->completed()->create();
    }

    /** @return array<int, string> */
    private function namesOnPage(User $viewer, array $query = []): array
    {
        $names = [];

        $this->actingAs($viewer)
            ->get(route('admin.supervisory.index', $query))
            ->assertOk()
            ->assertInertia(function (Assert $page) use (&$names) {
                $page->component('Admin/Supervisory/Index');
                $names = collect($page->toArray()['props']['participants']['data'])->pluck('name')->all();
            });

        return $names;
    }

    public function test_only_attendance_at_a_supervisory_development_course_counts(): void
    {
        $this->attended($this->participant('SDC GRADUATE'), $this->sdc());
        // A Leadership and Management run that is not an SDC is not monitored,
        // even though an SDC is usually catalogued under the same curriculum.
        $this->attended($this->participant('LEADERSHIP ONLY'), $this->leadership());
        $this->attended($this->participant('TECHNICAL ONLY'), $this->technical());

        // Registered for an SDC but never turned up, and one who withdrew.
        Registration::factory()->for($this->participant('NO SHOW'))->for($this->sdc())->approved()->create();
        Registration::factory()->for($this->participant('WITHDREW'))->for($this->sdc())->cancelled()
            ->create(['attended_at' => now()]);

        // Approved and present on a day counts, before the run is closed out.
        Registration::factory()->for($this->participant('PRESENT ON DAY ONE'))->for($this->sdc())->approved()
            ->create(['attended_at' => now()]);

        $this->assertEqualsCanonicalizing(
            ['SDC GRADUATE', 'PRESENT ON DAY ONE'],
            $this->namesOnPage($this->staff()),
        );
    }

    public function test_each_row_carries_the_whole_history_in_run_order(): void
    {
        $person = $this->participant('CAREER');
        $later = $this->sdc(['title' => 'SDC TRACK 2', 'starts_at' => now()->subMonth()]);
        $earlier = $this->sdc(['title' => 'SDC TRACK 1', 'starts_at' => now()->subYear()]);
        $this->attended($person, $later);
        $this->attended($person, $earlier);
        $this->attended($person, $this->leadership());
        $this->attended($person, $this->technical());

        // Filtering to the later run still shows the earlier one on the row.
        $this->actingAs($this->staff())
            ->get(route('admin.supervisory.index', ['training' => $later->id]))
            ->assertInertia(fn (Assert $page) => $page
                ->has('participants.data', 1)
                ->has('participants.data.0.trainings', 2)
                ->where('participants.data.0.trainings.0.title', 'SDC TRACK 1')
                ->where('participants.data.0.trainings.1.title', 'SDC TRACK 2')
            );
    }

    public function test_the_figures_count_sdc_attendance_only(): void
    {
        $run = $this->sdc(['starts_at' => now()]);
        $this->attended($this->participant('ALPHA'), $run);
        $this->attended($this->participant('BRAVO'), $run);
        $this->attended($this->participant('CHARLIE'), $this->sdc(['starts_at' => now()->subYear()]));
        $this->attended($this->participant('LEADERSHIP ONLY'), $this->leadership(['starts_at' => now()]));

        $this->actingAs($this->staff())
            ->get(route('admin.supervisory.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.participants', 3)
                ->where('stats.attendances', 3)
                ->where('stats.this_year', 2)
                ->where('stats.runs', 2)
            );
    }

    public function test_the_year_filter_reads_when_the_training_ran(): void
    {
        $this->attended($this->participant('LAST YEAR'), $this->sdc(['starts_at' => now()->subYear()]));
        $this->attended($this->participant('THIS YEAR'), $this->sdc(['starts_at' => now()]));

        $this->assertSame(['LAST YEAR'], $this->namesOnPage($this->staff(), ['year' => now()->subYear()->year]));
    }

    public function test_a_field_office_sees_only_its_own_participants(): void
    {
        $training = $this->sdc();
        $this->attended($this->participant('ALPHA', $this->officeA), $training);
        $this->attended($this->participant('BRAVO', $this->officeB), $training);

        $fieldOffice = $this->staff(Role::FieldOffice, $this->officeA);

        $this->assertSame(['ALPHA'], $this->namesOnPage($fieldOffice));
        // The office filter only narrows; it cannot widen a scoped account.
        $this->assertSame([], $this->namesOnPage($fieldOffice, ['office' => $this->officeB->id]));

        $this->actingAs($fieldOffice)
            ->get(route('admin.supervisory.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('stats.participants', 1)
                ->where('offices', [])
            );
    }

    public function test_a_field_office_with_no_office_sees_nobody(): void
    {
        $this->attended($this->participant('ALPHA'), $this->sdc());

        $this->assertSame([], $this->namesOnPage($this->staff(Role::FieldOffice)));
    }

    public function test_the_export_is_the_people_on_screen_and_is_scoped(): void
    {
        $training = $this->sdc(['title' => 'SUPERVISORY DEVELOPMENT COURSE']);
        $this->attended($this->participant('ALPHA', $this->officeA), $training);
        $this->attended($this->participant('BRAVO', $this->officeB), $training);
        $this->attended($this->participant('CHARLIE', $this->officeA), $this->leadership());

        $body = $this->actingAs($this->staff(Role::FieldOffice, $this->officeA))
            ->get(route('admin.exports.supervisory'))
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('ALPHA', $body);
        $this->assertStringContainsString('SUPERVISORY DEVELOPMENT COURSE', $body);
        $this->assertStringNotContainsString('BRAVO', $body);
        $this->assertStringNotContainsString('CHARLIE', $body);

        $this->assertDatabaseHas('activity_logs', ['action' => 'export.downloaded']);
    }

    public function test_every_staff_role_may_read_it_and_participants_may_not(): void
    {
        foreach ([Role::Admin, Role::SuperAdmin, Role::Management, Role::FieldOffice, Role::CollectingOfficer] as $role) {
            $this->flushSession();
            $this->actingAs($this->staff($role, $this->officeA))
                ->get(route('admin.supervisory.index'))
                ->assertOk();
        }

        $this->flushSession();
        $this->actingAs($this->participant('SOMEONE'))
            ->get(route('admin.supervisory.index'))
            ->assertForbidden();
    }

    public function test_status_labels_come_from_the_enum(): void
    {
        $this->attended($this->participant('ALPHA'), $this->sdc());

        $this->actingAs($this->staff())
            ->get(route('admin.supervisory.index'))
            ->assertInertia(fn (Assert $page) => $page
                ->where('participants.data.0.trainings.0.status', RegistrationStatus::Completed->value)
                ->where('participants.data.0.trainings.0.status_label', RegistrationStatus::Completed->label())
            );
    }
}
