<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\FieldOffice;
use App\Models\Profile;
use App\Models\User;
use Database\Seeders\DemoSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class UserManagementTest extends TestCase
{
    use RefreshDatabase;

    private function superAdmin(): User
    {
        return User::factory()->create([
            'role' => Role::SuperAdmin,
            'profile_completed_at' => now(),
        ]);
    }

    /*
     * The directory is HRD's to read and superadmin's to act on.
     *
     * v1's admin/hrd/collecting-officers page was exactly this — a read-only
     * list of the active field-office and HRD accounts, reachable by HRD —
     * and knowing which office has a collecting officer is how a payment gets
     * routed to the right desk. Only the administering half is superadmin's.
     */

    public function test_hrd_and_superadmins_reach_the_directory(): void
    {
        $participant = User::factory()->create(['profile_completed_at' => now()]);
        Profile::factory()->for($participant)->create();

        $this->actingAs($participant)->get('/admin/users')->assertForbidden();

        foreach ([Role::FieldOffice, Role::Management] as $role) {
            $staff = User::factory()->create(['role' => $role, 'profile_completed_at' => now()]);
            $this->actingAs($staff)->get('/admin/users')->assertForbidden();
        }

        $admin = User::factory()->create(['role' => Role::Admin, 'profile_completed_at' => now()]);

        $this->actingAs($admin)->get('/admin/users')->assertOk();
        $this->actingAs($this->superAdmin())->get('/admin/users')->assertOk();
    }

    public function test_hrd_reads_the_directory_without_being_offered_the_controls(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin, 'profile_completed_at' => now()]);

        $this->actingAs($admin)
            ->get('/admin/users')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canManage', false)
                // No edit screen to link to — that route is superadmin's.
                ->where('users.data.0.edit_url', null)
                ->etc()
            );

        $this->actingAs($this->superAdmin())
            ->get('/admin/users')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('canManage', true)
                ->etc()
            );
    }

    public function test_administering_an_account_stays_superadmin_only(): void
    {
        $admin = User::factory()->create(['role' => Role::Admin, 'profile_completed_at' => now()]);
        $target = User::factory()->create(['role' => Role::FieldOffice, 'profile_completed_at' => now()]);

        $this->actingAs($admin)->get("/admin/users/{$target->id}/edit")->assertForbidden();
        $this->actingAs($admin)->put("/admin/users/{$target->id}", [])->assertForbidden();
        $this->actingAs($admin)->post("/admin/users/{$target->id}/toggle")->assertForbidden();
    }

    public function test_the_list_shows_staff_only(): void
    {
        $participant = User::factory()->create(['profile_completed_at' => now()]);
        Profile::factory()->for($participant)->create();
        User::factory()->create(['role' => Role::Admin, 'profile_completed_at' => now()]);

        $this->actingAs($this->superAdmin())
            ->get('/admin/users')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Users/Index')
                // The acting superadmin plus the admin — never the participant.
                ->has('users.data', 2)
            );
    }

    public function test_the_list_shows_last_sign_in(): void
    {
        // The stamp is written from now() and asserted against now() formatted
        // a few milliseconds later, so a minute rolling over between the two
        // fails a test that has nothing to do with clocks.
        $this->freezeTime();

        $user = User::factory()->create([
            'name' => 'Zoe Lastlogin',
            'role' => Role::Admin,
            'profile_completed_at' => now(),
            'last_login_at' => now(),
        ]);

        $this->actingAs($this->superAdmin())
            ->get('/admin/users?search=Zoe')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->has('users.data', 1)
                ->where('users.data.0.last_login_at', now()->format('d M Y, g:i A'))
            );
    }

    /**
     * Point TRAINS at a fake IMIS directory answering with these employees.
     *
     * @param  list<array<string, mixed>>  $employees
     */
    private function imisDirectory(array $employees): void
    {
        config([
            'services.imis.directory_url' => 'https://imis.test/api/v1/tims/employees',
            'services.imis.directory_token' => 'tims-token',
        ]);

        Http::fake(['imis.test/api/v1/tims/employees' => Http::response(['data' => $employees])]);
    }

    /** @return array<string, mixed> */
    private function employee(int $id, string $officeCode, string $officeType, array $extra = []): array
    {
        return $extra + [
            'id' => $id, 'fname' => 'Juan', 'mname' => 'Dela', 'lname' => "Cruz{$id}",
            'email' => "staff{$id}@csc.gov.ph", 'position' => 'HR Specialist',
            'office_name' => $officeCode, 'office_code' => $officeCode, 'office_type' => $officeType,
            'role_code' => null,
        ];
    }

    public function test_the_directory_lists_who_has_an_imis_role_but_has_not_signed_in(): void
    {
        User::factory()->create(['role' => Role::Admin, 'imis_user_id' => 5]);
        User::factory()->create(['role' => Role::Admin, 'email' => 'staff6@csc.gov.ph']);
        User::factory()->create(['email' => 'staff7@csc.gov.ph']);

        $this->imisDirectory([
            $this->employee(1, 'LFO-I', 'field_office', ['role_code' => 'field-office']),
            $this->employee(2, 'HRD', 'regional_support_unit', ['role_code' => 'admin']),
            $this->employee(3, 'HRD', 'regional_support_unit'),                                // no role, never guessed
            $this->employee(4, 'ESD', 'regional_support_unit', ['role_code' => 'admin']),      // another division
            $this->employee(5, 'HRD', 'regional_support_unit', ['role_code' => 'admin']),      // already linked
            $this->employee(6, 'HRD', 'regional_support_unit', ['role_code' => 'admin']),      // staff account their sign-in will link
            $this->employee(7, 'HRD', 'regional_support_unit', ['role_code' => 'admin']),      // a participant has the address
            $this->employee(8, 'XFO', 'field_office', ['role_code' => 'field-office']),        // no such TRAINS office
        ]);

        $this->actingAs($this->superAdmin())
            ->get('/admin/users')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->missing('awaiting')
                ->loadDeferredProps(fn (AssertableInertia $reload) => $reload
                    ->where('awaiting', fn ($people) => collect($people)->pluck('id')->all() === [1, 2, 7, 8])
                    ->where('awaiting.0.role', Role::FieldOffice->value)
                    ->where('awaiting.0.problem', null)
                    ->where('awaiting.1.problem', null)
                    ->where('awaiting.2.problem', fn ($problem) => str_contains($problem, 'email address'))
                    ->where('awaiting.3.problem', fn ($problem) => str_contains($problem, 'field office'))
                )
            );
    }

    public function test_an_unreadable_imis_is_not_mistaken_for_an_empty_one(): void
    {
        config([
            'services.imis.directory_url' => 'https://imis.test/api/v1/tims/employees',
            'services.imis.directory_token' => 'tims-token',
        ]);
        Http::fake(['imis.test/*' => Http::response(['message' => 'Unauthorized.'], 401)]);

        $this->actingAs($this->superAdmin())
            ->get('/admin/users')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->loadDeferredProps(fn (AssertableInertia $reload) => $reload->where('awaiting', null))
            );
    }

    public function test_a_linked_account_can_only_be_switched_on_or_off(): void
    {
        $office = FieldOffice::where('code', 'lfoi')->first();
        $user = User::factory()->create([
            'role' => Role::Admin,
            'imis_user_id' => 60,
            'field_office_id' => $office->id,
            'profile_completed_at' => now(),
        ]);
        $superadmin = $this->superAdmin();

        foreach (['role' => Role::SuperAdmin->value, 'name' => 'Else', 'email' => 'else@example.com', 'field_office_id' => $office->id, 'password' => 'brandnewpass123'] as $field => $value) {
            $this->actingAs($superadmin)
                ->from("/admin/users/{$user->id}/edit")
                ->put("/admin/users/{$user->id}", [$field => $value, 'is_active' => false])
                ->assertSessionHasErrors($field);
        }

        $this->assertTrue($user->fresh()->is_active);

        $this->actingAs($superadmin)
            ->put("/admin/users/{$user->id}", ['is_active' => false])
            ->assertRedirect('/admin/users')
            ->assertSessionHasNoErrors();

        $user->refresh();

        $this->assertFalse($user->is_active);
        $this->assertSame(Role::Admin, $user->role);
        $this->assertSame($office->id, $user->field_office_id);
    }

    public function test_changing_away_from_field_office_clears_the_office(): void
    {
        $office = FieldOffice::where('code', 'lfoi')->first();
        $user = User::factory()->create([
            'role' => Role::FieldOffice,
            'field_office_id' => $office->id,
            'profile_completed_at' => now(),
        ]);

        $this->actingAs($this->superAdmin())
            ->put("/admin/users/{$user->id}", [
                'name' => $user->name,
                'email' => $user->email,
                'role' => Role::Admin->value,
                'is_active' => true,
            ])
            ->assertRedirect('/admin/users');

        $user->refresh();

        $this->assertSame(Role::Admin, $user->role);
        $this->assertNull($user->field_office_id);
    }

    public function test_password_is_only_changed_when_supplied(): void
    {
        $user = User::factory()->create([
            'role' => Role::Admin,
            'password' => 'originalpass123',
            'profile_completed_at' => now(),
        ]);
        $original = $user->password;

        $this->actingAs($this->superAdmin())->put("/admin/users/{$user->id}", [
            'name' => $user->name,
            'email' => $user->email,
            'role' => Role::Admin->value,
            'is_active' => true,
        ]);

        $this->assertSame($original, $user->fresh()->password);

        $this->actingAs($this->superAdmin())->put("/admin/users/{$user->id}", [
            'name' => $user->name,
            'email' => $user->email,
            'role' => Role::Admin->value,
            'is_active' => true,
            'password' => 'brandnewpass123',
            'password_confirmation' => 'brandnewpass123',
        ]);

        $this->assertTrue(Hash::check('brandnewpass123', $user->fresh()->password));
    }

    public function test_a_superadmin_cannot_change_their_own_role_or_deactivate_themselves(): void
    {
        $me = $this->superAdmin();
        User::factory()->create(['role' => Role::SuperAdmin, 'profile_completed_at' => now()]);

        $this->actingAs($me)
            ->from("/admin/users/{$me->id}/edit")
            ->put("/admin/users/{$me->id}", [
                'name' => $me->name,
                'email' => $me->email,
                'role' => Role::Admin->value,
                'is_active' => true,
            ])
            ->assertSessionHasErrors('role');

        $this->actingAs($me)
            ->from('/admin/users')
            ->post("/admin/users/{$me->id}/toggle")
            ->assertSessionHasErrors('user');

        $this->assertSame(Role::SuperAdmin, $me->fresh()->role);
        $this->assertTrue($me->fresh()->is_active);
    }

    public function test_the_last_active_superadmin_cannot_be_demoted_or_deactivated(): void
    {
        $only = $this->superAdmin();
        $other = User::factory()->create(['role' => Role::SuperAdmin, 'profile_completed_at' => now()]);

        // Demoting the second one is fine while another remains…
        $this->actingAs($only)->put("/admin/users/{$other->id}", [
            'name' => $other->name,
            'email' => $other->email,
            'role' => Role::Admin->value,
            'is_active' => true,
        ])->assertRedirect('/admin/users');

        // …but now `$only` is the last one, and an admin acting on them fails.
        $actor = User::factory()->create(['role' => Role::SuperAdmin, 'profile_completed_at' => now()]);
        $actor->update(['is_active' => false]);

        $this->actingAs($only)
            ->from('/admin/users')
            ->post("/admin/users/{$only->id}/toggle")
            ->assertSessionHasErrors('user');

        $this->assertTrue($only->fresh()->is_active);
    }

    public function test_a_deactivated_account_cannot_sign_in(): void
    {
        User::factory()->create([
            'email' => 'off@csc.gov.ph',
            'password' => 'sikretokong123',
            'role' => Role::Admin,
            'is_active' => false,
            'profile_completed_at' => now(),
        ]);

        $this->from('/login')
            ->post('/login', ['email' => 'off@csc.gov.ph', 'password' => 'sikretokong123'])
            ->assertRedirect('/login')
            ->assertSessionHasErrors('form');

        $this->assertGuest();
    }

    public function test_the_demo_seeder_creates_a_participant_and_no_staff(): void
    {
        // Staff come from ImisStaffSeeder, linked to IMIS. The fixed staff
        // logins this seeder used to make were invented colleagues nobody in
        // the office could sign in as.
        $this->seed(DemoSeeder::class);

        $participant = User::where('email', 'participant@example.com')->firstOrFail();

        // role and is_active are not mass-assignable: fill() would drop them.
        $this->assertSame(Role::Participant, $participant->role);
        $this->assertTrue($participant->is_active);
        $this->assertSame(0, User::where('role', '!=', Role::Participant)->count());
    }

    public function test_a_participant_account_cannot_be_edited_here(): void
    {
        $participant = User::factory()->create(['profile_completed_at' => now()]);
        Profile::factory()->for($participant)->create();

        $this->actingAs($this->superAdmin())
            ->get("/admin/users/{$participant->id}/edit")
            ->assertNotFound();
    }
}
