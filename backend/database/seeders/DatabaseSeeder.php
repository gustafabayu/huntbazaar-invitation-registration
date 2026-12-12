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
     * No admin account is seeded; PRD 6.22 requires a secure bootstrap
     * command instead of hardcoded credentials.
     */
    public function run(): void
    {
        $this->call([
            GenderOptionSeeder::class,
            InvitationStatusSeeder::class,
            NotificationStatusSeeder::class,
        ]);
    }
}
