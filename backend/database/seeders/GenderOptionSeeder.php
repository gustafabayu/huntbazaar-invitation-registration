<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class GenderOptionSeeder extends Seeder
{
    /**
     * Seed the approved gender options (DEC-006: male/female only).
     */
    public function run(): void
    {
        $now = now();

        $options = [
            [
                'code' => 'MALE',
                'label' => 'Male',
                'is_active' => true,
                'display_order' => 1,
            ],
            [
                'code' => 'FEMALE',
                'label' => 'Female',
                'is_active' => true,
                'display_order' => 2,
            ],
        ];

        DB::table('gender_options')->upsert(
            array_map(fn (array $option): array => $option + [
                'created_at' => $now,
                'updated_at' => $now,
            ], $options),
            ['code'],
            ['label', 'is_active', 'display_order', 'updated_at'],
        );
    }
}
