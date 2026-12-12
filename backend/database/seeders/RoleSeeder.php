<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class RoleSeeder extends Seeder
{
    /**
     * Seed the user role lookup rows from PRD 1.6 and 6.4.
     */
    public function run(): void
    {
        $now = now();

        $roles = [
            [
                'code' => 'INVITEE',
                'name' => 'Invitee',
                'description' => 'Memegang invitation link dan mengisi form satu kali; tidak memiliki akun.',
            ],
            [
                'code' => 'ADMIN',
                'name' => 'Admin',
                'description' => 'Mengelola undangan dan melihat status serta data pendaftaran.',
            ],
            [
                'code' => 'SUPER_ADMIN',
                'name' => 'Super Admin',
                'description' => 'Administrasi admin dan konfigurasi sistem bila diperlukan.',
            ],
        ];

        DB::table('roles')->upsert(
            array_map(fn (array $role): array => $role + [
                'created_at' => $now,
                'updated_at' => $now,
            ], $roles),
            ['code'],
            ['name', 'description', 'updated_at'],
        );
    }
}
