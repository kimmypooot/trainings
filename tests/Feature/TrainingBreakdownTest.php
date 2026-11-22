<?php

namespace Tests\Feature;

use App\Enums\PaymentMethod;
use App\Enums\PaymentStatus;
use App\Enums\RegistrationStatus;
use App\Enums\Role;
use App\Enums\TrainingMode;
use App\Enums\TrainingStatus;
use App\Models\FieldOffice;
use App\Models\Payment;
use App\Models\Profile;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/**
 * The Field Office Breakdown — participants per training, by field office,
 * ported from OTRS's FO Breakdown.
 *
 * Two things matter and each has cases here: that every count lands in the
 * right column (the payment states have to mean what the roster means by
 * them), and that a Field Office can never see another office's people —
 * through the screen, through a hand-edited `?office=`, or through the export.
 */
class TrainingBreakdownTest extends TestCase
{
    use RefreshDatabase;

    private FieldOffice $mine;

    private FieldOffice $theirs;

    protected function setUp(): void
    {
        parent::setUp();

        [$this->mine, $this->theirs] = FieldOffice::active()->take(2)->get()->all();
    }

    private function admin(): User
    {
        return User::factory()->create(['role' => Role::Admin, 'profile_completed_at' => now()]);
    }

    private function fieldOffice(?FieldOffice $office): User
    {
        return User::factory()->create([
            'role' => Role::FieldOffice,
            'field_office_id' => $office?->getKey(),
            'profile_completed_at' => now(),
        ]);
    }

    private function enrol(Training $training, FieldOffice $office, RegistrationStatus $status = RegistrationStatus::Approved): Registration
    {
        $user = User::factory()->create(['profile_completed_at' => now()]);
        Profile::factory()->for($user)->create(['field_office_id' => $office->getKey()]);

        return Registration::factory()->create([
            'user_id' => $user->id,
            'training_id' => $training->id,
            'status' => $status,
        ]);
    }

    private function pay(Registration $registration, PaymentStatus $status, PaymentMethod $method = PaymentMethod::Online): void
    {
        Payment::factory()->create([
            'registration_id' => $registration->id,
            'user_id' => $registration->user_id,
            'training_id' => $registration->training_id,
            'status' => $status,
            'payment_method' => $method,
        ]);
    }

    /** A paid training with one participant in every state, all from $office. */
    private function paidTrainingWithEveryState(FieldOffice $office, string $title = 'RECORDS MANAGEMENT'): Training
    {
        $training = Training::factory()->create([
            'title' => $title,
            'status' => TrainingStatus::Published,
            'payment_required' => true,
            'payment_amount' => 1500,
            'capacity' => 40,
            'mode' => TrainingMode::FaceToFace,
        ]);

        $this->pay($this->enrol($training, $office), PaymentStatus::Verified, PaymentMethod::Cash);
        $this->pay($this->enrol($training, $office), PaymentStatus::Pending);
        $this->pay($this->enrol($training, $office), PaymentStatus::Verified, PaymentMethod::Promissory);
        $this->enrol($training, $office);
        $this->enrol($training, $office, RegistrationStatus::Pending);
        $this->enrol($training, $office, RegistrationStatus::Waitlisted);
        $this->enrol($training, $office, RegistrationStatus::Cancelled);

        return $training;
    }

    public function test_every_participant_lands_in_the_right_column(): void
    {
        $this->paidTrainingWithEveryState($this->mine);

        $this->actingAs($this->admin())
            ->get('/admin/trainings/breakdown')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Trainings/Breakdown')
                ->where('rows.data.0.title', 'RECORDS MANAGEMENT')
                ->where('rows.data.0.capacity', 40)
                // Pending + approved hold a slot; waitlisted and cancelled do not.
                ->where('rows.data.0.counts', [
                    'total' => 5,
                    'paid' => 1,
                    'for_verification' => 1,
                    'promissory' => 1,
                    'unpaid' => 2,
                    'free' => 0,
                    'waitlisted' => 1,
                    'cancelled' => 1,
                ])
                ->where('totals.total', 5)
                ->where('scopeLabel', 'All field offices')
            );
    }

    public function test_a_free_training_counts_its_people_as_free(): void
    {
        $training = Training::factory()->create(['status' => TrainingStatus::Published, 'payment_required' => false]);
        $this->enrol($training, $this->mine);
        $this->enrol($training, $this->theirs);

        $this->actingAs($this->admin())
            ->get('/admin/trainings/breakdown')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('rows.data.0.counts.free', 2)
                ->where('rows.data.0.counts.unpaid', 0)
                ->where('rows.data.0.counts.total', 2)
            );
    }

    public function test_hrd_can_narrow_to_one_office_and_see_only_its_trainings(): void
    {
        $shared = $this->paidTrainingWithEveryState($this->mine, 'SHARED RUN');
        $this->enrol($shared, $this->theirs);
        $this->enrol(Training::factory()->create(['title' => 'THEIRS ONLY', 'status' => TrainingStatus::Published]), $this->theirs);

        $this->actingAs($this->admin())
            ->get('/admin/trainings/breakdown?office='.$this->mine->id)
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.title', 'SHARED RUN')
                ->where('rows.data.0.counts.total', 5)
                ->where('scopeLabel', $this->mine->name)
            );
    }

    public function test_a_field_office_sees_its_own_people_only_whatever_it_asks_for(): void
    {
        $shared = $this->paidTrainingWithEveryState($this->mine, 'SHARED RUN');
        $this->enrol($shared, $this->theirs);
        $this->enrol(Training::factory()->create(['title' => 'THEIRS ONLY', 'status' => TrainingStatus::Published]), $this->theirs);

        $this->actingAs($this->fieldOffice($this->mine))
            ->get('/admin/trainings/breakdown?office='.$this->theirs->id)
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.title', 'SHARED RUN')
                ->where('rows.data.0.counts.total', 5)
                ->where('scoped', true)
                ->where('offices', [])
                ->where('scopeLabel', $this->mine->name)
            );
    }

    public function test_a_field_office_with_no_office_sees_nothing(): void
    {
        $this->paidTrainingWithEveryState($this->mine);

        $this->actingAs($this->fieldOffice(null))
            ->get('/admin/trainings/breakdown')
            ->assertInertia(fn (AssertableInertia $page) => $page->has('rows.data', 0)->where('totals.total', 0));
    }

    public function test_drafts_are_left_out_and_modes_filter_with_counts(): void
    {
        Training::factory()->create(['title' => 'A DRAFT', 'status' => TrainingStatus::Draft]);
        Training::factory()->create(['title' => 'ONLINE RUN', 'status' => TrainingStatus::Published, 'mode' => TrainingMode::Online]);
        Training::factory()->create(['title' => 'ROOM RUN', 'status' => TrainingStatus::Published, 'mode' => TrainingMode::FaceToFace]);

        $this->actingAs($this->admin())
            ->get('/admin/trainings/breakdown?mode=online')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('rows.data', 1)
                ->where('rows.data.0.title', 'ONLINE RUN')
                ->where('modeCounts.all', 2)
                ->where('modeCounts.online', 1)
                ->where('modeCounts.face_to_face', 1)
            );
    }

    public function test_the_export_is_the_same_table_with_a_total_and_the_same_scope(): void
    {
        $shared = $this->paidTrainingWithEveryState($this->mine, 'SHARED RUN');
        $this->enrol($shared, $this->theirs);
        $this->enrol(Training::factory()->create(['title' => 'THEIRS ONLY', 'status' => TrainingStatus::Published]), $this->theirs);

        $csv = $this->actingAs($this->fieldOffice($this->mine))
            ->get('/admin/exports/trainings-breakdown?office='.$this->theirs->id)
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString('SHARED RUN', $csv);
        $this->assertStringNotContainsString('THEIRS ONLY', $csv);
        $this->assertStringContainsString('Total', $csv);
        $this->assertStringContainsString($this->mine->name, $csv);
    }

    // --- One training, every field office -----------------------------------

    public function test_picking_a_training_lists_every_field_office_with_its_counts(): void
    {
        $training = $this->paidTrainingWithEveryState($this->mine, 'SHARED RUN');
        $this->pay($this->enrol($training, $this->theirs), PaymentStatus::Verified, PaymentMethod::Cash);

        $offices = FieldOffice::active()->count();

        $this->actingAs($this->admin())
            ->get("/admin/trainings/breakdown?training={$training->id}")
            ->assertOk()
            ->assertInertia(function (AssertableInertia $page) use ($offices) {
                $page->where('training.title', 'SHARED RUN')
                    // Every active office has a row, the empty ones included.
                    ->has('officeRows', $offices)
                    ->where('totals.total', 6)
                    ->where('totals.paid', 2)
                    ->where('rows', null);

                $rows = collect($page->toArray()['props']['officeRows'])->keyBy('id');
                $this->assertSame(5, $rows[$this->mine->id]['counts']['total']);
                $this->assertSame(1, $rows[$this->mine->id]['counts']['paid']);
                $this->assertSame(1, $rows[$this->theirs->id]['counts']['total']);
                $this->assertSame(1, $rows[$this->theirs->id]['counts']['paid']);
                $this->assertSame(0, $rows->except([$this->mine->id, $this->theirs->id])->sum('counts.total'));
            });
    }

    public function test_a_field_office_picking_a_training_sees_only_its_own_row(): void
    {
        $training = $this->paidTrainingWithEveryState($this->mine, 'SHARED RUN');
        $this->enrol($training, $this->theirs);

        $this->actingAs($this->fieldOffice($this->mine))
            ->get("/admin/trainings/breakdown?training={$training->id}&office={$this->theirs->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('officeRows', 1)
                ->where('officeRows.0.id', $this->mine->id)
                ->where('officeRows.0.counts.total', 5)
                ->where('totals.total', 5)
            );

        $csv = $this->actingAs($this->fieldOffice($this->mine))
            ->get("/admin/exports/trainings-breakdown?training={$training->id}")
            ->assertOk()
            ->streamedContent();

        $this->assertStringContainsString($this->mine->name, $csv);
        $this->assertStringNotContainsString($this->theirs->name, $csv);
    }

    public function test_a_draft_cannot_be_picked(): void
    {
        $draft = Training::factory()->create(['status' => TrainingStatus::Draft]);

        $this->actingAs($this->admin())
            ->get("/admin/trainings/breakdown?training={$draft->id}")
            ->assertInertia(fn (AssertableInertia $page) => $page->where('training', null)->where('filters.training', null));
    }

    public function test_the_breakdown_is_staff_only(): void
    {
        $participant = User::factory()->create(['profile_completed_at' => now()]);

        $this->actingAs($participant)->get('/admin/trainings/breakdown')->assertForbidden();
    }

    public function test_the_trainings_list_offers_the_button(): void
    {
        $this->actingAs($this->fieldOffice($this->mine))->get('/admin/trainings')->assertOk();
        $this->assertStringContainsString(
            '/admin/trainings/breakdown',
            (string) file_get_contents(resource_path('js/Pages/Admin/Trainings/Index.vue')),
        );
    }
}
