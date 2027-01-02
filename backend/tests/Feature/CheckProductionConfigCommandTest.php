<?php

namespace Tests\Feature;

use App\Support\ProductionDatabaseInspector;
use Illuminate\Support\Carbon;
use Mockery;
use RuntimeException;
use Tests\TestCase;

class CheckProductionConfigCommandTest extends TestCase
{
    protected function setUp(): void
    {
        parent::setUp();

        Carbon::setTestNow(Carbon::parse('2027-01-02T10:00:00+07:00'));
    }

    protected function tearDown(): void
    {
        Carbon::setTestNow();

        parent::tearDown();
    }

    private function setValidConfig(): void
    {
        config([
            'app.env' => 'production',
            'app.debug' => false,
            'app.url' => 'https://huntbazaar.example.com',
            'app.timezone' => 'Asia/Jakarta',
            'app.key' => 'base64:'.base64_encode(str_repeat('a', 32)),
            'app.cipher' => 'AES-256-CBC',
            'huntbazaar.event.timezone' => 'Asia/Jakarta',
            'huntbazaar.event.date' => '2026-12-12',
            'huntbazaar.deadline.override_at' => '2027-06-01T10:00:00+07:00',
            'huntbazaar.deadline.technical_test_received_at' => null,
            'huntbazaar.deadline.timezone' => 'Asia/Jakarta',
            'mail.default' => 'smtp',
            'mail.mailers.smtp' => ['transport' => 'smtp', 'host' => 'smtp.example.com'],
            'mail.from.address' => 'no-reply@huntbazaar.example.com',
            'mail.from.name' => 'HUNTBAZAAR',
            'queue.default' => 'database',
            'queue.connections.database' => [
                'driver' => 'database',
                'retry_after' => 90,
                'after_commit' => true,
                'queue' => 'default',
            ],
            'queue.failed.driver' => 'database-uuids',
            'session.driver' => 'database',
            'session.secure' => true,
            'session.http_only' => true,
            'cache.default' => 'database',
            'database.default' => 'pgsql',
            'database.connections.pgsql' => [
                'driver' => 'pgsql',
                'username' => 'huntbazaar',
                'password' => 'secret',
            ],
        ]);
    }

    private function setInvalidDatabaseConfig(): void
    {
        config([
            'database.default' => 'sqlite',
            'database.connections.sqlite' => ['driver' => 'sqlite'],
        ]);
    }

    private function mockInspector(bool $privileged = false, bool $jobs = true, bool $failedJobs = true): void
    {
        $inspector = Mockery::mock(ProductionDatabaseInspector::class);
        $inspector->shouldReceive('roleIsPrivileged')->once()->andReturn($privileged);
        $inspector->shouldReceive('hasTable')->with('jobs')->once()->andReturn($jobs);
        $inspector->shouldReceive('hasTable')->with('failed_jobs')->once()->andReturn($failedJobs);
        $this->app->instance(ProductionDatabaseInspector::class, $inspector);
    }

    public function test_valid_production_configuration_passes(): void
    {
        $this->setValidConfig();
        $this->mockInspector();

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('Production configuration check passed.')
            ->assertExitCode(0);
    }

    public function test_non_production_environment_and_debug_fail(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config([
            'app.env' => 'local',
            'app.debug' => true,
        ]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] APP_ENV must be production.')
            ->expectsOutput('[FAIL] APP_DEBUG must be false.')
            ->assertExitCode(1);
    }

    public function test_non_https_and_local_urls_fail(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config(['app.url' => 'https://localhost']);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] APP_URL must use a non-local production host.')
            ->assertExitCode(1);

        config(['app.url' => 'http://localhost:8000']);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] APP_URL must be an https URL.')
            ->expectsOutput('[FAIL] APP_URL must use a non-local production host.')
            ->assertExitCode(1);
    }

    public function test_timezone_mismatch_and_invalid_identifiers_fail(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config(['app.timezone' => 'UTC']);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] APP_TIMEZONE must match the event timezone.')
            ->assertExitCode(1);

        config([
            'app.timezone' => 'Asia/Jakarta',
            'huntbazaar.event.timezone' => 'Not/AZone',
        ]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] Event timezone is not configured with a valid timezone identifier.')
            ->assertExitCode(1);
    }

    public function test_missing_or_invalid_event_date_fails(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config(['huntbazaar.event.date' => null]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] HUNTBAZAAR_EVENT_DATE is required in production.')
            ->assertExitCode(1);

        config(['huntbazaar.event.date' => '2026-02-30']);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutputToContain('HUNTBAZAAR_EVENT_DATE must be a valid ISO date')
            ->assertExitCode(1);
    }

    public function test_missing_deadline_fails_safely(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config(['huntbazaar.deadline.override_at' => null]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] Registration deadline: Registration deadline is not configured.')
            ->assertExitCode(1);
    }

    public function test_past_deadline_fails_unless_allow_closed_is_passed(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config(['huntbazaar.deadline.override_at' => '2026-12-20T10:00:00+07:00']);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutputToContain('is not in the future; pass --allow-closed')
            ->assertExitCode(1);

        $this->setValidConfig();
        $this->mockInspector();
        config(['huntbazaar.deadline.override_at' => '2026-12-20T10:00:00+07:00']);

        $this->artisan('huntbazaar:check-production-config', ['--allow-closed' => true])
            ->expectsOutputToContain('[WARN] Registration deadline 2026-12-20T10:00:00+07:00 is in the past')
            ->expectsOutput('Production configuration check passed.')
            ->assertExitCode(0);
    }

    public function test_missing_or_malformed_app_key_fails(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();

        config(['app.key' => '']);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] APP_KEY must be configured.')
            ->assertExitCode(1);

        config(['app.key' => 'base64:'.base64_encode('too-short')]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] APP_KEY must be a valid key for the configured cipher.')
            ->assertExitCode(1);
    }

    public function test_log_mailer_and_missing_sender_fail(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config([
            'mail.default' => 'log',
            'mail.from.address' => 'not-an-email',
            'mail.from.name' => '',
        ]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] MAIL_MAILER must use a real production transport, not log/array/null.')
            ->expectsOutput('[FAIL] MAIL_FROM_ADDRESS must be a valid sender email address.')
            ->expectsOutput('[FAIL] MAIL_FROM_NAME must be configured.')
            ->assertExitCode(1);
    }

    public function test_invalid_queue_configuration_fails(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config([
            'queue.default' => 'sync',
            'queue.connections.database.retry_after' => 60,
            'queue.connections.database.after_commit' => false,
            'queue.failed.driver' => 'null',
        ]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] QUEUE_CONNECTION must be database.')
            ->expectsOutput('[FAIL] Queue retry_after must exceed the 60-second worker timeout.')
            ->expectsOutput('[FAIL] Queue connection must dispatch jobs after commit.')
            ->expectsOutput('[FAIL] Failed jobs must be stored in the database.')
            ->assertExitCode(1);
    }

    public function test_ephemeral_session_and_cache_stores_fail(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();
        config([
            'session.driver' => 'array',
            'session.secure' => false,
            'session.http_only' => false,
            'cache.default' => 'array',
        ]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] SESSION_DRIVER must use a persistent store.')
            ->expectsOutput('[FAIL] SESSION_SECURE_COOKIE must be true in production.')
            ->expectsOutput('[FAIL] SESSION_HTTP_ONLY must be true.')
            ->expectsOutput('[FAIL] CACHE_STORE must use a persistent store.')
            ->assertExitCode(1);
    }

    public function test_non_pgsql_database_and_unsafe_credentials_fail(): void
    {
        $this->setValidConfig();
        $this->setInvalidDatabaseConfig();

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] DB_CONNECTION must use the pgsql driver in production.')
            ->assertExitCode(1);

        $this->setValidConfig();
        config([
            'database.connections.pgsql.username' => 'postgres',
            'database.connections.pgsql.password' => '',
        ]);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] DB_USERNAME must be a dedicated least-privilege role.')
            ->expectsOutput('[FAIL] DB_PASSWORD must be supplied by the deployment environment or secret manager.')
            ->assertExitCode(1);
    }

    public function test_privileged_database_role_fails(): void
    {
        $this->setValidConfig();
        $this->mockInspector(true);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] Database role must not have superuser, createdb, or createrole privileges.')
            ->assertExitCode(1);
    }

    public function test_database_connection_failure_fails(): void
    {
        $this->setValidConfig();
        $inspector = Mockery::mock(ProductionDatabaseInspector::class);
        $inspector->shouldReceive('roleIsPrivileged')->once()->andThrow(new RuntimeException('connection refused'));
        $this->app->instance(ProductionDatabaseInspector::class, $inspector);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] Database connection check failed.')
            ->assertExitCode(1);
    }

    public function test_missing_queue_tables_fail(): void
    {
        $this->setValidConfig();
        $this->mockInspector(false, false, false);

        $this->artisan('huntbazaar:check-production-config')
            ->expectsOutput('[FAIL] Required queue table jobs is missing; run migrations.')
            ->expectsOutput('[FAIL] Required queue table failed_jobs is missing; run migrations.')
            ->assertExitCode(1);
    }
}
