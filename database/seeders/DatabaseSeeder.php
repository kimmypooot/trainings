<?php

namespace Database\Seeders;

use Illuminate\Database\Console\Seeds\WithoutModelEvents;
use Illuminate\Database\Seeder;

class DatabaseSeeder extends Seeder
{
    use WithoutModelEvents;

    /**
     * Seed the application's database.
     *
     * Order matters: offices first, since every profile points at one and every
     * agency is served by one, then the staff as IMIS grants them (linked to
     * their IMIS accounts, so they sign in through IMIS), then the demo
     * participant login, then the randomised participants, and finally the
     * activity that hangs off those accounts.
     */
    public function run(): void
    {
        $this->call([
            FieldOfficeSeeder::class,
            AgencySeeder::class,
            ImisStaffSeeder::class,
            DemoSeeder::class,
            SampleUsersSeeder::class,
            SampleActivitySeeder::class,
        ]);
    }
}
