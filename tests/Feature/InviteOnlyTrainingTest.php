<?php

namespace Tests\Feature;

use App\Enums\ChargeTo;
use App\Enums\RegistrationStatus;
use App\Enums\Role;
use App\Models\Profile;
use App\Models\Registration;
use App\Models\Training;
use App\Models\User;
use App\Support\PublicCatalogService;
use App\Support\RegistrationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

/** A run only people holding its link can find or join. */
class InviteOnlyTrainingTest extends TestCase
{
    use RefreshDatabase;

    private function participant(): User
    {
        $user = User::factory()->create(['profile_completed_at' => now()]);
        Profile::factory()->for($user)->create();

        return $user->refresh();
    }

    private function staff(Role $role): User
    {
        return User::factory()->create(['role' => $role, 'profile_completed_at' => now()])->refresh();
    }

    private function inviteOnly(): Training
    {
        return Training::factory()->create(['invite_only' => true, 'starts_at' => now()->addWeek()]);
    }

    public function test_it_is_left_out_of_every_public_and_participant_list(): void
    {
        $hidden = $this->inviteOnly();
        $open = Training::factory()->create(['starts_at' => now()->addWeek()]);

        $this->assertSame([$open->id], PublicCatalogService::query()->pluck('id')->all());

        $this->actingAs($this->participant())
            ->get(route('trainings.index', ['details' => $hidden->id]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('trainings.data', 1)
                ->where('trainings.data.0.id', $open->id)
                ->where('details', null));

        $this->get(route('trainings.calendar', ['month' => $hidden->starts_at->format('Y-m')]))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('trainings', 1)
                ->where('trainings.0.id', $open->id));
    }

    public function test_the_page_opens_only_with_the_link_or_a_registration(): void
    {
        $training = $this->inviteOnly();
        $participant = $this->participant();

        $this->actingAs($participant);
        $this->get(route('trainings.show', $training->slug))->assertNotFound();
        $this->get(route('trainings.show', ['training' => $training->slug, 'invite' => 'wrong']))->assertNotFound();
        $this->get($training->inviteUrl())->assertOk();

        Registration::factory()->create(['user_id' => $participant->id, 'training_id' => $training->id]);

        $this->get(route('trainings.show', $training->slug))
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page->where('invited', false)->where('invite', null));
    }

    public function test_registering_needs_the_current_link(): void
    {
        $training = $this->inviteOnly();
        $participant = $this->participant();
        $post = fn (array $extra) => $this->actingAs($participant)->post(
            route('registrations.store', $training),
            ['charge_to' => ChargeTo::cases()[0]->value, ...$extra],
        );

        $post([])->assertSessionHasErrors('registration');
        $post(['invite' => 'wrong'])->assertSessionHasErrors('registration');
        $this->assertSame(0, Registration::count());

        $post(['invite' => $training->invite_token])->assertSessionHasNoErrors();
        $this->assertSame(1, Registration::count());
    }

    public function test_a_walk_in_needs_no_link(): void
    {
        $registration = RegistrationService::register($this->participant(), $this->inviteOnly(), [], walkIn: true);

        $this->assertSame(RegistrationStatus::Approved, $registration->status);
    }

    public function test_hrd_replaces_the_link_and_the_old_one_stops_working(): void
    {
        $training = $this->inviteOnly();
        $old = $training->invite_token;

        $this->actingAs($this->staff(Role::Admin))
            ->post(route('admin.trainings.invite-link', $training))
            ->assertRedirect();

        $training->refresh();
        $this->assertFalse($training->admitsInvite($old));
        $this->assertTrue($training->admitsInvite($training->invite_token));
        $this->assertDatabaseHas('activity_logs', ['action' => 'training.invite_link_replaced']);
    }

    public function test_only_hrd_gets_the_link(): void
    {
        $training = $this->inviteOnly();

        $this->actingAs($this->staff(Role::Management));
        $this->get(route('admin.trainings.roster', $training))
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('training.invite_only', true)
                ->where('inviteUrl', null));
        $this->post(route('admin.trainings.invite-link', $training))->assertForbidden();

        $this->flushSession();

        $this->actingAs($this->staff(Role::Admin))
            ->get(route('admin.trainings.roster', $training))
            ->assertInertia(fn (AssertableInertia $page) => $page->where('inviteUrl', $training->inviteUrl()));
    }
}
