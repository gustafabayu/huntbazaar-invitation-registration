<?php

namespace App\Console\Commands;

use App\Models\InvitationEmailDelivery;
use App\Models\Notification;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

class QueueStatusCommand extends Command
{
    protected $signature = 'huntbazaar:queue-status';

    protected $description = 'Report database queue backlog, failed jobs, and mail delivery/notification outcomes';

    public function handle(): int
    {
        $jobsTable = (string) config('queue.connections.database.table', 'jobs');
        $queue = (string) config('queue.connections.database.queue', 'default');
        $now = now()->timestamp;

        $pendingQuery = fn () => DB::table($jobsTable)
            ->where('queue', $queue)
            ->whereNull('reserved_at')
            ->where('available_at', '<=', $now);

        $pending = $pendingQuery()->count();
        $delayed = DB::table($jobsTable)
            ->where('queue', $queue)
            ->whereNull('reserved_at')
            ->where('available_at', '>', $now)
            ->count();
        $reserved = DB::table($jobsTable)
            ->where('queue', $queue)
            ->whereNotNull('reserved_at')
            ->count();
        $retrying = DB::table($jobsTable)
            ->where('queue', $queue)
            ->where('attempts', '>', 0)
            ->count();

        $oldestCreatedAt = $pendingQuery()->min('created_at');
        $oldestPendingAge = $oldestCreatedAt === null
            ? 'none'
            : (string) max(0, $now - (int) $oldestCreatedAt);

        $failedJobs = DB::table((string) config('queue.failed.table', 'failed_jobs'))->count();

        $deliveryCounts = InvitationEmailDelivery::query()
            ->join('email_delivery_statuses', 'email_delivery_statuses.id', '=', 'invitation_email_deliveries.status_id')
            ->groupBy('email_delivery_statuses.code')
            ->selectRaw('email_delivery_statuses.code as status_code, count(*) as total')
            ->toBase()
            ->pluck('total', 'status_code');

        $notificationCounts = Notification::query()
            ->join('notification_statuses', 'notification_statuses.id', '=', 'notifications.status_id')
            ->groupBy('notification_statuses.code')
            ->selectRaw('notification_statuses.code as status_code, count(*) as total')
            ->toBase()
            ->pluck('total', 'status_code');

        $this->line("Pending jobs: {$pending}");
        $this->line("Delayed jobs: {$delayed}");
        $this->line("Reserved jobs: {$reserved}");
        $this->line("Retrying jobs (attempts > 0): {$retrying}");
        $this->line("Oldest pending job age (seconds): {$oldestPendingAge}");
        $this->line("Failed jobs: {$failedJobs}");
        $this->line('Invitation deliveries: '.$this->formatCounts(
            ['QUEUED', 'SENDING', 'SENT', 'RETRYING', 'FAILED'],
            $deliveryCounts,
        ));
        $this->line('Thank-you notifications: '.$this->formatCounts(
            ['SCHEDULED', 'PROCESSING', 'SENT', 'RETRYING', 'FAILED'],
            $notificationCounts,
        ));

        $failedDeliveries = (int) ($deliveryCounts['FAILED'] ?? 0);
        $failedNotifications = (int) ($notificationCounts['FAILED'] ?? 0);

        if ($failedJobs > 0 || $failedDeliveries > 0 || $failedNotifications > 0) {
            $this->error('Queue health check failed: failed jobs or failed mail deliveries need operator attention.');

            return self::FAILURE;
        }

        $this->info('Queue health check passed.');

        return self::SUCCESS;
    }

    /**
     * @param  array<int, string>  $codes
     * @param  Collection<string, int|string>  $counts
     */
    private function formatCounts(array $codes, Collection $counts): string
    {
        return implode(', ', array_map(
            static fn (string $code): string => $code.'='.(int) ($counts[$code] ?? 0),
            $codes,
        ));
    }
}
