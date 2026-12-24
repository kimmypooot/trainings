<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\ActivityLog;
use App\Models\FieldOffice;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/** Staff accounts follow IMIS between sign-ins, and a broken answer changes nothing. */
class ImisStaffSyncTest extends TestCase
{
    use RefreshDatabase;

    /** @var array<string, mixed>|null null answers 500 */
    private ?array $answer = null;

    protected function setUp(): void
    {
        parent::setUp();

        config(['services.imis.directory_url' => 'https://imis.test/employees', 'services.imis.directory_token' => 'token']);
        Http::fake(['imis.test/*' => fn () => $this->answer === null ? Http::response([], 500) : Http::response($this->answer)]);

        // So no test turns on the last-superadmin rule by accident.
        User::factory()->create(['role' => Role::SuperAdmin]);
    }

    private function staff(int $imisId, Role $role, array $extra = []): User
    {
        return User::factory()->create($extra + ['imis_user_id' => $imisId, 'role' => $role, 'name' => "Juan D. Cruz{$imisId}", 'email' => "staff{$imisId}@csc.gov.ph"]);
    }

    /** @return array<string, mixed> */
    private function grant(int $id, string $role, string $office = 'HRD', string $type = 'regional_support_unit'): array
    {
        return ['id' => $id, 'fname' => 'Juan', 'mname' => 'Dela', 'lname' => "Cruz{$id}", 'email' => "staff{$id}@csc.gov.ph", 'office_code' => $office, 'office_type' => $type, 'role_code' => $role];
    }

    private function syncWith(array ...$accounts): void
    {
        $this->answer = ['data' => [], 'accounts' => $accounts];
        $this->artisan('tims:sync-imis-staff')->assertSuccessful();
    }

    public function test_a_transfer_in_imis_changes_the_role_and_office_here(): void
    {
        $user = $this->staff(1, Role::Admin);
        $token = $user->remember_token;

        $this->syncWith($this->grant(1, 'field-office', 'LFO-I', 'field_office'));

        $user->refresh();
        $this->assertSame(Role::FieldOffice, $user->role);
        $this->assertSame(FieldOffice::where('imis_code', 'LFO-I')->value('id'), $user->field_office_id);
        $this->assertNotSame($token, $user->remember_token);

        $log = ActivityLog::where('action', 'user.updated')->sole();
        $this->assertNull($log->causer_id);
        $this->assertSame('admin', $log->properties['from']['role']);
        $this->assertSame('field-office', $log->properties['to']['role']);

        // Nothing moved since, so nothing more is recorded.
        $this->syncWith($this->grant(1, 'field-office', 'LFO-I', 'field_office'));
        $this->assertSame(1, ActivityLog::count());
    }

    public function test_a_role_removed_in_imis_ends_access_and_its_return_restores_it(): void
    {
        $user = $this->staff(1, Role::Admin);

        $this->syncWith($this->grant(2, 'admin'));
        $this->assertFalse($user->refresh()->is_active);

        $this->syncWith($this->grant(1, 'management', 'ORD'));
        $this->assertTrue($user->refresh()->is_active);
        $this->assertSame(Role::Management, $user->role);
        $this->assertNull($user->imis_access_ended_at);
    }

    public function test_an_account_a_superadmin_switched_off_stays_off(): void
    {
        $user = $this->staff(1, Role::Admin, ['is_active' => false]);

        $this->syncWith($this->grant(2, 'admin'));
        $this->syncWith($this->grant(1, 'admin'));

        $this->assertFalse($user->refresh()->is_active);
    }

    public function test_a_field_office_role_outside_a_field_office_ends_access(): void
    {
        $user = $this->staff(1, Role::Admin);

        $this->syncWith($this->grant(1, 'field-office', 'HRD'));

        $this->assertFalse($user->refresh()->is_active);
    }

    public function test_an_unreadable_or_empty_answer_changes_nothing(): void
    {
        $user = $this->staff(1, Role::Admin);

        foreach ([null, ['data' => []], ['accounts' => null], ['accounts' => []]] as $answer) {
            $this->answer = $answer;
            $this->artisan('tims:sync-imis-staff')->assertFailed();
        }

        $this->assertTrue($user->refresh()->is_active);
        $this->assertSame(0, ActivityLog::count());
    }

    public function test_the_last_active_superadmin_is_never_removed(): void
    {
        User::query()->delete();
        $only = $this->staff(1, Role::SuperAdmin);

        $this->syncWith($this->grant(2, 'admin'));
        $this->syncWith($this->grant(1, 'admin'));

        $this->assertTrue($only->refresh()->is_active);
        $this->assertSame(Role::SuperAdmin, $only->role);
    }

    public function test_an_address_in_use_elsewhere_is_skipped_but_the_role_still_follows(): void
    {
        User::factory()->create(['email' => 'staff1@csc.gov.ph']);
        $user = $this->staff(1, Role::Admin, ['email' => 'old@csc.gov.ph']);

        $this->syncWith($this->grant(1, 'management', 'ORD'));

        $this->assertSame('old@csc.gov.ph', $user->refresh()->email);
        $this->assertSame(Role::Management, $user->role);
    }
}
