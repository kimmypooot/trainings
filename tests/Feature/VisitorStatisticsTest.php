<?php

namespace Tests\Feature;

use App\Enums\Role;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Inertia\Testing\AssertableInertia;
use Tests\TestCase;

class VisitorStatisticsTest extends TestCase
{
    use RefreshDatabase;

    private function superadmin(): User
    {
        return User::factory()->create(['role' => Role::SuperAdmin, 'profile_completed_at' => now()]);
    }

    /**
     * @param  array<string, int>  $days
     */
    private function seedDays(array $days, int $allTime): void
    {
        foreach ($days as $day => $total) {
            DB::table('site_visit_days')->insert(['day' => $day, 'total' => $total, 'created_at' => now(), 'updated_at' => now()]);
        }

        DB::table('site_visits')->insert(['key' => 'site', 'total' => $allTime, 'created_at' => now(), 'updated_at' => now()]);
    }

    public function test_a_visit_is_filed_under_the_day_it_happened_once_per_session(): void
    {
        $this->travelTo('2026-11-22 07:30:00');

        $this->get('/')->assertOk();
        $this->get('/')->assertOk();

        $this->assertSame(1, (int) DB::table('site_visit_days')->where('day', '2026-11-22')->value('total'));
        $this->assertSame(1, (int) DB::table('site_visits')->where('key', 'site')->value('total'));
    }

    public function test_the_page_breaks_visits_down_by_day_month_quarter_and_year(): void
    {
        $this->travelTo('2026-11-22 10:00:00');

        $this->seedDays([
            '2025-03-15' => 7,
            '2026-01-10' => 4,
            '2026-02-03' => 6,
            '2026-11-02' => 5,
            '2026-11-21' => 3,
        ], allTime: 125);

        // Already counted this session, so opening the page adds nothing.
        $this->actingAs($this->superadmin())
            ->withSession(['visitor_counted' => true])
            ->get('/admin/visitors')
            ->assertOk()
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->component('Admin/Visitors')
                ->where('summary.today', 0)
                ->where('summary.yesterday', 3)
                ->where('summary.month', 8)
                ->where('summary.quarter', 8)
                ->where('summary.year', 18)
                ->where('summary.all_time', 125)
                // 125 counted in all, 25 of them filed under a day.
                ->where('summary.untracked', 100)
                // Periods stop at today: no December, no Q4 days after the 22nd.
                ->has('daily', 22)
                ->where('daily.1.value', 5)
                ->where('daily.20.value', 3)
                ->has('monthly', 11)
                ->where('monthly.0.value', 4)
                ->where('monthly.1.value', 6)
                ->where('monthly.10.value', 8)
                ->has('quarterly', 4)
                ->where('quarterly.0.value', 10)
                ->where('quarterly.3.value', 8)
                ->where('yearly', [
                    ['key' => '2025', 'label' => '2025', 'value' => 7],
                    ['key' => '2026', 'label' => '2026', 'value' => 18],
                ])
                ->where('years', [2026, 2025])
            );
    }

    public function test_the_pickers_choose_a_past_period_and_refuse_a_future_one(): void
    {
        $this->travelTo('2026-11-22 10:00:00');
        $this->seedDays(['2025-03-15' => 7], allTime: 7);

        $superadmin = $this->superadmin();

        $this->actingAs($superadmin)
            ->get('/admin/visitors?month=2025-03&year=2025')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', ['month' => '2025-03', 'year' => 2025])
                ->has('daily', 31)
                ->where('daily.14.value', 7)
                ->has('monthly', 12)
                ->where('quarterly.0.value', 7)
            );

        // A month that has not happened, and a year before tracking began,
        // fall back to the current period rather than erroring.
        $this->actingAs($superadmin)
            ->get('/admin/visitors?month=2027-01&year=1999')
            ->assertInertia(fn (AssertableInertia $page) => $page
                ->where('filters', ['month' => '2026-11', 'year' => 2026])
            );
    }

    public function test_the_page_is_superadmin_only(): void
    {
        foreach ([Role::Admin, Role::Management, Role::FieldOffice] as $role) {
            $this->flushSession();
            $user = User::factory()->create(['role' => $role, 'profile_completed_at' => now()]);

            $this->actingAs($user)->get('/admin/visitors')->assertForbidden();
        }
    }
}
