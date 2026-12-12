<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class InvitationStatusSeeder extends Seeder
{
    /**
     * Seed the invitation status lookup rows from PRD 6.6.
     */
    public function run(): void
    {
        $now = now();

        $statuses = [
            [
                'code' => 'PENDING_SEND',
                'label' => 'Menunggu dikirim',
                'description' => 'Invitation tersimpan dan menunggu email dikirim.',
                'is_terminal' => false,
                'display_order' => 1,
            ],
            [
                'code' => 'SENT',
                'label' => 'Terkirim',
                'description' => 'Mail provider menerima request pengiriman invitation.',
                'is_terminal' => false,
                'display_order' => 2,
            ],
            [
                'code' => 'OPENED',
                'label' => 'Dibuka',
                'description' => 'Link pernah diakses; belum tentu manusia karena email scanner dapat melakukan prefetch.',
                'is_terminal' => false,
                'display_order' => 3,
            ],
            [
                'code' => 'REGISTERED',
                'label' => 'Terdaftar',
                'description' => 'Invitee menyelesaikan pendaftaran.',
                'is_terminal' => true,
                'display_order' => 4,
            ],
            [
                'code' => 'EXPIRED',
                'label' => 'Kedaluwarsa',
                'description' => 'Deadline lewat dan belum registered.',
                'is_terminal' => true,
                'display_order' => 5,
            ],
            [
                'code' => 'REVOKED',
                'label' => 'Dicabut',
                'description' => 'Invitation/token dicabut admin.',
                'is_terminal' => true,
                'display_order' => 6,
            ],
        ];

        DB::table('invitation_statuses')->upsert(
            array_map(fn (array $status): array => $status + [
                'created_at' => $now,
                'updated_at' => $now,
            ], $statuses),
            ['code'],
            ['label', 'description', 'is_terminal', 'display_order', 'updated_at'],
        );
    }
}
