<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\FieldOffice;
use App\Models\User;
use Database\Seeders\ImisStaffSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Staff are seeded as IMIS grants them, linked to their IMIS accounts, and
 * each one is the account their first real sign-in would have made.
 */
class ImisStaffSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_every_shipped_grant_is_seeded_linked_and_without_a_password(): void
    {
        $this->seed(ImisStaffSeeder::class);

        $records = collect(ImisStaffSeeder::records());
        $staff = User::whereNotNull('imis_user_id')->get();

        // Every grant but the ones the sign-in itself would refuse.
        $this->assertSame($records->count() - $this->refusedBySignIn($records), $staff->count());

        foreach ($staff as $user) {
            $this->assertTrue($user->role->isStaff(), "{$user->email} is not staff.");
            $this->assertFalse($user->hasPassword(), "{$user->email} has a TRAINS password.");
            $this->assertStringEndsWith('@csc.gov.ph', $user->email);
            $this->assertTrue($user->is_active);
        }

        // The invariant field-office scoping rests on: no field-office account
        // without an office, which would fail closed and see nothing.
        $this->assertSame(0, User::where('role', Role::FieldOffice)->whereNull('field_office_id')->count());
    }

    public function test_the_shipped_list_names_only_offices_tims_has(): void
    {
        // A field-office grant whose IMIS unit has no TRAINS office is skipped,
        // so a typo in an office code would silently drop a person.
        $codes = FieldOffice::whereNotNull('imis_code')->pluck('imis_code')->all();

        foreach (ImisStaffSeeder::records() as $imis) {
            if (in_array($imis['office_type'], ['field_office', 'satellite_office'], true)) {
                $this->assertContains($imis['office_code'], $codes, "{$imis['email']} names an unknown office.");
            }

            $this->assertNotNull(Role::tryFrom($imis['role_code']), "{$imis['email']} has an unknown role.");
        }
    }

    public function test_a_seeded_account_is_exactly_what_signing_in_from_imis_produces(): void
    {
        $this->seed(ImisStaffSeeder::class);

        $imis = collect(ImisStaffSeeder::records())->firstWhere('role_code', 'field-office');
        $seeded = User::where('imis_user_id', $imis['id'])->firstOrFail();

        config(['services.imis.sso_url' => 'https://imis.test/api/v1/sso/validate', 'services.imis.audience' => 'tims.test']);
        Http::fake(['imis.test/api/*' => Http::response(['success' => true, 'user' => $imis + ['photo_url' => null]])]);

        $this->post('/sso', ['sso_token' => 'abc'])->assertRedirect(route('admin.dashboard'));

        $signedIn = $seeded->fresh();
        $this->assertAuthenticatedAs($signedIn);
        // Same row, nothing renamed or moved by the sign-in.
        $this->assertSame(1, User::where('email', $imis['email'])->count());
        $this->assertSame($seeded->name, $signedIn->name);
        $this->assertSame($seeded->field_office_id, $signedIn->field_office_id);
        $this->assertSame($seeded->role, $signedIn->role);
    }

    public function test_a_field_office_grant_outside_a_field_office_is_skipped(): void
    {
        $this->seed(ImisStaffSeeder::class);

        foreach (ImisStaffSeeder::records() as $imis) {
            if ($imis['role_code'] === 'field-office' && ! in_array($imis['office_type'], ['field_office', 'satellite_office'], true)) {
                $this->assertDatabaseMissing('users', ['imis_user_id' => $imis['id']]);
            }
        }
    }

    public function test_it_links_an_unlinked_staff_account_and_never_a_participant(): void
    {
        [$staff, $participant] = collect(ImisStaffSeeder::records())
            ->filter(fn ($imis) => $imis['role_code'] === 'admin')
            ->take(2)
            ->values()
            ->all();

        $existing = User::factory()->create(['email' => $staff['email'], 'role' => Role::Management]);
        $external = User::factory()->create(['email' => $participant['email'], 'role' => Role::Participant]);

        $this->seed(ImisStaffSeeder::class);
        $this->seed(ImisStaffSeeder::class);

        $existing->refresh();
        $this->assertSame($staff['id'], $existing->imis_user_id);
        $this->assertSame(Role::Admin, $existing->role);

        // A matching address must never promote an outsider to staff.
        $this->assertSame(Role::Participant, $external->fresh()->role);
        $this->assertNull($external->fresh()->imis_user_id);
        $this->assertSame(1, User::where('email', $participant['email'])->count());
    }

    /**
     * @param  Collection<int, array<string, mixed>>  $records
     */
    private function refusedBySignIn($records): int
    {
        return $records->filter(fn ($imis) => $imis['role_code'] === 'field-office'
            && ! in_array($imis['office_type'], ['field_office', 'satellite_office'], true))->count();
    }
}
