<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class UserStatusSeeder extends Seeder
{
    /**
     * Seed the user status lookup rows from PRD 6.5.
     */
    public function run(): void
    {
        $now = now();

        $statuses = [
            [
                'code' => 'ACTIVE',
                'label' => 'Active',
            ],
            [
                'code' => 'DISABLED',
                'label' => 'Disabled',
            ],
        ];

        DB::table('user_statuses')->upsert(
            array_map(fn (array $status): array => $status + [
                'created_at' => $now,
                'updated_at' => $now,
            ], $statuses),
            ['code'],
            ['label', 'updated_at'],
        );
    }
}
