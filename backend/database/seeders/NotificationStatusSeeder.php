<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class NotificationStatusSeeder extends Seeder
{
    /**
     * Seed the notification status lookup rows from PRD 6.15.
     */
    public function run(): void
    {
        $now = now();

        $statuses = [
            [
                'code' => 'SCHEDULED',
                'label' => 'Dijadwalkan',
                'description' => 'Thank-you notification tercatat dan menunggu dikirim.',
            ],
            [
                'code' => 'PROCESSING',
                'label' => 'Diproses',
                'description' => 'Job pengiriman sedang berjalan.',
            ],
            [
                'code' => 'SENT',
                'label' => 'Terkirim',
                'description' => 'Mail provider menerima request pengiriman.',
            ],
            [
                'code' => 'RETRYING',
                'label' => 'Dicoba ulang',
                'description' => 'Pengiriman gagal sementara dan dijadwalkan ulang.',
            ],
            [
                'code' => 'FAILED',
                'label' => 'Gagal',
                'description' => 'Pengiriman gagal permanen setelah batas percobaan.',
            ],
        ];

        DB::table('notification_statuses')->upsert(
            array_map(fn (array $status): array => $status + [
                'created_at' => $now,
                'updated_at' => $now,
            ], $statuses),
            ['code'],
            ['label', 'description', 'updated_at'],
        );
    }
}
