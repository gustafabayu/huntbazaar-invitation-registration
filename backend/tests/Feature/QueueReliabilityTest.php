<?php

namespace Tests\Feature;

use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Tests\TestCase;

class QueueReliabilityTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        $this->artisan('migrate:fresh')->assertExitCode(0);

        config(['queue.default' => 'database']);
    }

    public function test_database_queue_dispatches_after_transaction_commit(): void
    {
        $this->assertTrue(config('queue.connections.database.after_commit'));

        foreach (['jobs', 'job_batches', 'failed_jobs'] as $table) {
            $this->assertTrue(Schema::hasTable($table));
        }

        DB::transaction(function (): void {
            Queue::connection('database')->push(new SuccessfulQueueTestJob);

            $this->assertDatabaseCount('jobs', 0);
        });

        $this->assertDatabaseCount('jobs', 1);

        DB::beginTransaction();
        Queue::connection('database')->push(new SuccessfulQueueTestJob);
        DB::rollBack();

        $this->assertDatabaseCount('jobs', 1);
    }

    public function test_worker_retries_with_bounded_backoff_and_exposes_final_failure(): void
    {
        Queue::connection('database')->push(new AlwaysFailingQueueTestJob);

        foreach ([60, 300, 900] as $attempt => $backoff) {
            DB::table('jobs')->update(['available_at' => now()->timestamp]);

            Artisan::call('queue:work', [
                'connection' => 'database',
                '--once' => true,
                '--queue' => 'default',
                '--tries' => 4,
                '--backoff' => '60,300,900',
                '--timeout' => 60,
                '--sleep' => 0,
            ]);

            $job = DB::table('jobs')->first();

            $this->assertNotNull($job);
            $this->assertSame($attempt + 1, (int) $job->attempts);
            $this->assertLessThanOrEqual(
                1,
                abs((int) $job->available_at - now()->timestamp - $backoff),
            );
        }

        DB::table('jobs')->update(['available_at' => now()->timestamp]);

        Artisan::call('queue:work', [
            'connection' => 'database',
            '--once' => true,
            '--queue' => 'default',
            '--tries' => 4,
            '--backoff' => '60,300,900',
            '--timeout' => 60,
            '--sleep' => 0,
        ]);

        $this->assertDatabaseCount('jobs', 0);
        $this->assertDatabaseCount('failed_jobs', 1);

        Artisan::call('queue:failed', ['--json' => true]);

        $failedJobs = json_decode(Artisan::output(), true, flags: JSON_THROW_ON_ERROR);

        $this->assertSame(AlwaysFailingQueueTestJob::class, $failedJobs[0]['class']);
    }
}

class SuccessfulQueueTestJob implements ShouldQueue
{
    public function handle(): void {}
}

class AlwaysFailingQueueTestJob implements ShouldQueue
{
    public int $tries = 4;

    public function handle(): void
    {
        throw new \RuntimeException('Expected test queue failure.');
    }
}
