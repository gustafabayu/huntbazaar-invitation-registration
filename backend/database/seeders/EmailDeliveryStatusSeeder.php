<?php

namespace Database\Seeders;

use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class EmailDeliveryStatusSeeder extends Seeder
{
    /**
     * Seed the email delivery status lookup rows from PRD 6.9.
     */
    public function run(): void
    {
        $now = now();

        $statuses = [
            [
                'code' => 'QUEUED',
                'label' => 'Queued',
                'description' => 'Delivery tercatat dan menunggu diproses queue.',
            ],
            [
                'code' => 'SENDING',
                'label' => 'Sending',
                'description' => 'Job pengiriman sedang menghubungi provider.',
            ],
            [
                'code' => 'SENT',
                'label' => 'Sent',
                'description' => 'Provider menerima request pengiriman.',
            ],
            [
                'code' => 'RETRYING',
                'label' => 'Retrying',
                'description' => 'Pengiriman gagal sementara dan dijadwalkan ulang.',
            ],
            [
                'code' => 'FAILED',
                'label' => 'Failed',
                'description' => 'Pengiriman gagal permanen setelah batas percobaan.',
            ],
        ];

        DB::table('email_delivery_statuses')->upsert(
            array_map(fn (array $status): array => $status + [
                'created_at' => $now,
                'updated_at' => $now,
            ], $statuses),
            ['code'],
            ['label', 'description', 'updated_at'],
        );
    }
}
