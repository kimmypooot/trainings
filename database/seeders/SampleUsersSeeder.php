<?php

namespace Database\Seeders;

use App\Enums\Role;
use App\Models\FieldOffice;
use App\Models\Profile;
use App\Models\User;
use Database\Seeders\Concerns\SeedsRandomly;
use Illuminate\Database\Seeder;
use Illuminate\Support\Str;

/**
 * A randomised population of participants.
 *
 * Distinct from DemoSeeder, which creates one participant at a known address
 * for logging in. This one fills the system out — enough people, spread across
 * enough offices, that listings paginate and office scoping has something to
 * actually scope.
 *
 * Participants only. Staff used to be minted here too, at invented
 * csc.gov.ph addresses; they are managed in IMIS and now come from
 * ImisStaffSeeder, linked to the real accounts that sign in through it.
 *
 * Additive by design: every run mints new accounts rather than replacing what
 * is there, so it can be run repeatedly to grow a test dataset.
 */
class SampleUsersSeeder extends Seeder
{
    use SeedsRandomly;

    /** Shared across every seeded account, since these are all throwaway logins. */
    public const PASSWORD = 'Password123';

    /** Set this to replay a previous run's dataset exactly. */
    public const SEED_ENV = 'SAMPLE_USERS_SEED';

    /**
     * A counter that makes each seeded email unique without asking the database
     * once per account — see uniqueEmail().
     *
     * Started from the highest existing user id in run(), which is read exactly
     * once. That keeps both properties this seeder needs and which pull in
     * opposite directions: an *additive* run (the seeder is meant to be run
     * repeatedly to grow a dataset) must not reissue addresses the last run
     * already used, and a *replay* — same seed, users cleared first — must
     * reproduce them precisely. Reading the maximum once satisfies the first
     * without making the number of Faker draws depend on database state, which
     * is what broke the second.
     */
    private int $accountsIssued = 0;

    /**
     * How many participants to create, as [min, max].
     *
     * Enough that a directory paginates; a list of three people does not
     * surface pagination or scoping bugs.
     */
    private const PARTICIPANTS = [18, 30];

    public function run(): void
    {
        if ($this->blockedInProduction('SampleUsersSeeder')) {
            return;
        }

        $seed = $this->applySeed(self::SEED_ENV);

        // Read once, before any account is minted, so the count of Faker draws
        // per account stays fixed. See the property's own note.
        $this->accountsIssued = (int) User::max('id');

        $offices = FieldOffice::active()->pluck('id');

        if ($offices->isEmpty()) {
            $this->command->warn('No active field offices found — seeding them first.');
            $this->call(FieldOfficeSeeder::class);
            $offices = FieldOffice::active()->pluck('id');
        }

        $count = fake()->numberBetween(...self::PARTICIPANTS);

        for ($i = 0; $i < $count; $i++) {
            $this->participant($offices);
        }

        $this->report([Role::Participant->label() => $count], $seed);
    }

    /**
     * A participant, with the completed profile the gate requires.
     */
    private function participant($offices): void
    {
        $user = $this->account();

        $profile = Profile::factory()->for($user)->create([
            'field_office_id' => $offices->isNotEmpty() ? fake()->randomElement($offices->all()) : null,
            // Roughly a fifth of any real cohort has something catering needs
            // to know about, and the roster summary counts them.
            'food_restrictions_details' => fake()->boolean(20)
                ? mb_strtoupper(fake()->randomElement([
                    'no pork', 'vegetarian', 'no seafood', 'lactose intolerant', 'halal',
                ]))
                : null,
            'is_pwd' => fake()->boolean(8),
        ]);

        // users.name is composed from the profile, exactly as ProfileController does.
        $user->forceFill(['name' => $profile->fullName()])->save();
    }

    /**
     * `role` and `is_active` decide access and are not mass-assignable, so
     * they are forced rather than filled — passing them to fill() drops them
     * silently.
     */
    private function account(): User
    {
        $name = mb_strtoupper(fake()->name());

        $user = new User([
            'name' => $name,
            'email' => $this->uniqueEmail($name),
            'password' => self::PASSWORD,
        ]);

        $user->forceFill([
            'role' => Role::Participant,
            // A few deactivated accounts, so the login guard and the user
            // listing have something real to show.
            'is_active' => fake()->boolean(92),
            'email_verified_at' => now(),
            // The profile is written immediately after this.
            'profile_completed_at' => now(),
        ])->save();

        return $user;
    }

    /**
     * Readable addresses that say what the account is for, kept unique with a
     * short suffix rather than a bare faker address.
     */
    private function uniqueEmail(string $name): string
    {
        $slug = Str::slug(Str::of($name)->explode(' ')->first() ?: 'user');

        /*
         * The suffix comes from Faker rather than Str::random(), which draws on
         * random_bytes and would ignore the seed — leaving a "reproducible" run
         * that quietly produced different addresses every time.
         *
         * It also draws *exactly once* per account, which is the part that
         * matters and the part this used to get wrong. It was a
         * `do { … } while (User::where('email', $email)->exists())` loop, so a
         * collision spent an extra draw and shifted every subsequent value in
         * the run — and whether a collision happened depended on rows already in
         * the table. That made "same seed, same dataset" a claim the seeder
         * could not keep: the number of draws was a function of database state,
         * not of the seed. It is the reason
         * SampleUsersSeederTest::test_the_faker_seed_makes_a_run_reproducible
         * failed intermittently, and only in a full-suite run, where earlier
         * tests had left rows behind.
         *
         * A monotonic counter makes the address unique by construction instead.
         * Faker still supplies the flavour, the count of draws is now fixed at
         * one, and uniqueness no longer asks the database anything.
         */
        return sprintf(
            '%s.%s%02d@%s',
            $slug,
            Str::lower(fake()->bothify('??')),
            ++$this->accountsIssued,
            'example.com',
        );
    }

    /**
     * @param  array<string, int>  $created
     */
    private function report(array $created, int $seed): void
    {
        foreach ($created as $label => $count) {
            $this->command->line("  {$label}: {$count}");
        }

        $this->command->info('Sample users seeded. Password for every account: '.self::PASSWORD);
        $this->reportSeed($seed, self::SEED_ENV);
    }
}
