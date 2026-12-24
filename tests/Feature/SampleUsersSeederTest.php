<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\Profile;
use App\Models\User;
use Database\Seeders\SampleUsersSeeder;
use Faker\Factory;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use ReflectionMethod;
use Tests\TestCase;

class SampleUsersSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_seeds_participants_and_no_staff(): void
    {
        // Staff are managed in IMIS and seeded linked to it by ImisStaffSeeder.
        // The invented csc.gov.ph colleagues this used to mint were accounts
        // nobody in the office could sign in as.
        $this->seed(SampleUsersSeeder::class);

        $this->assertGreaterThan(0, User::where('role', Role::Participant)->count());
        $this->assertSame(0, User::where('role', '!=', Role::Participant)->count());
        $this->assertSame(0, User::where('email', 'like', '%@csc.gov.ph')->count());
    }

    public function test_every_participant_has_a_completed_profile(): void
    {
        $this->seed(SampleUsersSeeder::class);

        $participants = User::where('role', Role::Participant)->get();

        foreach ($participants as $participant) {
            $profile = Profile::where('user_id', $participant->getKey())->first();

            $this->assertNotNull($profile, "{$participant->email} has no profile.");
            $this->assertNotNull($participant->profile_completed_at);
            // users.name is composed from the profile, as ProfileController does.
            $this->assertSame($profile->fullName(), $participant->name);
        }
    }

    public function test_seeded_accounts_can_actually_sign_in(): void
    {
        $this->seed(SampleUsersSeeder::class);

        $user = User::where('role', Role::Participant)->where('is_active', true)->firstOrFail();

        $this->assertTrue(Hash::check(SampleUsersSeeder::PASSWORD, $user->password));

        $this->post('/login', [
            'email' => $user->email,
            'password' => SampleUsersSeeder::PASSWORD,
        ])->assertRedirect();

        $this->assertAuthenticatedAs($user);
    }

    /**
     * Faker reseeds the shared stream when a generator is destroyed, and the
     * ones earlier tests leave behind are destroyed whenever PHP gets to it.
     */
    public function test_a_discarded_faker_generator_does_not_undo_the_seed(): void
    {
        $applySeed = new ReflectionMethod(SampleUsersSeeder::class, 'applySeed');
        $seeder = new SampleUsersSeeder;

        putenv('SAMPLE_USERS_SEED=4242');

        try {
            $applySeed->invoke($seeder, 'SAMPLE_USERS_SEED');
            $expected = fake()->numberBetween(1, 1_000_000);

            Factory::create();
            $applySeed->invoke($seeder, 'SAMPLE_USERS_SEED');
            gc_collect_cycles();

            $this->assertSame($expected, fake()->numberBetween(1, 1_000_000));
        } finally {
            putenv('SAMPLE_USERS_SEED');
        }
    }

    public function test_the_faker_seed_makes_a_run_reproducible(): void
    {
        putenv('SAMPLE_USERS_SEED=4242');

        try {
            $this->seed(SampleUsersSeeder::class);
            $first = User::orderBy('id')->pluck('email')->all();

            // Clear the accounts and replay with the same seed. Profiles go
            // with them via the cascade on profiles.user_id.
            User::query()->delete();

            $this->seed(SampleUsersSeeder::class);
            $second = User::orderBy('id')->pluck('email')->all();

            $this->assertNotEmpty($first);
            $this->assertSame($first, $second, 'The same seed must reproduce the same dataset.');
        } finally {
            putenv('SAMPLE_USERS_SEED');
        }
    }

    public function test_running_twice_adds_more_accounts_rather_than_failing(): void
    {
        $this->seed(SampleUsersSeeder::class);
        $first = User::count();

        $this->seed(SampleUsersSeeder::class);

        $this->assertGreaterThan($first, User::count());
    }

    public function test_it_refuses_to_run_in_production(): void
    {
        $this->app->detectEnvironment(fn () => 'production');

        // --force is what gets us past Laravel's own production confirmation
        // prompt, so the seeder's internal guard is the thing under test here
        // rather than the framework's.
        $this->artisan('db:seed', [
            '--class' => SampleUsersSeeder::class,
            '--force' => true,
        ])->assertSuccessful();

        $this->assertSame(0, User::count(), 'Known credentials must never be seeded in production.');
    }
}
