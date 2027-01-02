<?php

namespace App\Console\Commands;

use App\Support\EventConfiguration;
use App\Support\ProductionDatabaseInspector;
use App\Support\RegistrationDeadline;
use Illuminate\Console\Command;
use RuntimeException;
use Throwable;

class CheckProductionConfigCommand extends Command
{
    protected $signature = 'huntbazaar:check-production-config
                            {--allow-closed : Allow deployment after the registration deadline has passed}';

    protected $description = 'Validate production configuration per PRD 22.1 and fail safely on invalid settings';

    private array $failures = [];

    private array $warnings = [];

    public function handle(): int
    {
        $this->failures = [];
        $this->warnings = [];

        $this->checkEnvironment();
        $this->checkUrl();
        $this->checkTimezones();
        $this->checkEventDate();
        $this->checkDeadline();
        $this->checkApplicationKey();
        $this->checkMail();
        $this->checkQueue();
        $this->checkSessionAndCache();
        $this->checkDatabase();

        foreach ($this->warnings as $warning) {
            $this->warn("[WARN] {$warning}");
        }

        foreach ($this->failures as $failure) {
            $this->error("[FAIL] {$failure}");
        }

        if ($this->failures !== []) {
            $this->error('Production configuration check failed.');

            return self::FAILURE;
        }

        $this->info('Production configuration check passed.');

        return self::SUCCESS;
    }

    private function checkEnvironment(): void
    {
        if (config('app.env') !== 'production') {
            $this->addFailure('APP_ENV must be production.');
        }

        if (config('app.debug') !== false) {
            $this->addFailure('APP_DEBUG must be false.');
        }
    }

    private function checkUrl(): void
    {
        $url = config('app.url');
        $parts = is_string($url) ? parse_url($url) : false;

        if (! is_array($parts) || ($parts['scheme'] ?? null) !== 'https') {
            $this->addFailure('APP_URL must be an https URL.');
        }

        $host = strtolower((string) ($parts['host'] ?? ''));
        if ($host === '' || in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
            $this->addFailure('APP_URL must use a non-local production host.');
        }
    }

    private function checkTimezones(): void
    {
        $appTimezone = config('app.timezone');
        if (! is_string($appTimezone) || ! in_array($appTimezone, timezone_identifiers_list(), true)) {
            $this->addFailure('APP_TIMEZONE must be a valid timezone identifier.');

            return;
        }

        try {
            $eventTimezone = EventConfiguration::timezone();
        } catch (RuntimeException $e) {
            $this->addFailure($e->getMessage());

            return;
        }

        if ($appTimezone !== $eventTimezone) {
            $this->addFailure('APP_TIMEZONE must match the event timezone.');
        }
    }

    private function checkEventDate(): void
    {
        try {
            $date = EventConfiguration::date();
        } catch (RuntimeException $e) {
            $this->addFailure('HUNTBAZAAR_EVENT_DATE must be a valid ISO date: '.$e->getMessage());

            return;
        }

        if ($date === null) {
            $this->addFailure('HUNTBAZAAR_EVENT_DATE is required in production.');
        }
    }

    private function checkDeadline(): void
    {
        try {
            $deadline = RegistrationDeadline::resolve();
        } catch (RuntimeException $e) {
            $this->addFailure('Registration deadline: '.$e->getMessage());

            return;
        }

        if ($deadline->lessThanOrEqualTo(now())) {
            if ($this->option('allow-closed')) {
                $this->warnings[] = "Registration deadline {$deadline->toIso8601String()} is in the past; registration resolves as closed.";
            } else {
                $this->addFailure("Registration deadline {$deadline->toIso8601String()} is not in the future; pass --allow-closed if deploying after the deadline.");
            }
        }
    }

    private function checkApplicationKey(): void
    {
        $key = config('app.key');

        if (! is_string($key) || trim($key) === '') {
            $this->addFailure('APP_KEY must be configured.');

            return;
        }

        $cipher = (string) config('app.cipher', 'AES-256-CBC');
        $expectedBytes = str_contains($cipher, 'AES-128') ? 16 : 32;
        $raw = str_starts_with($key, 'base64:') ? base64_decode(substr($key, 7), true) : $key;

        if ($raw === false || strlen($raw) !== $expectedBytes) {
            $this->addFailure('APP_KEY must be a valid key for the configured cipher.');
        }
    }

    private function checkMail(): void
    {
        $default = config('mail.default');
        $mailers = config('mail.mailers', []);

        if (! is_string($default) || ! is_array($mailers) || ! array_key_exists($default, $mailers)) {
            $this->addFailure('MAIL_MAILER must name a configured mailer.');
        } elseif (in_array($default, ['log', 'array', 'null', ''], true)) {
            $this->addFailure('MAIL_MAILER must use a real production transport, not log/array/null.');
        }

        $fromAddress = config('mail.from.address');
        if (! is_string($fromAddress) || filter_var($fromAddress, FILTER_VALIDATE_EMAIL) === false) {
            $this->addFailure('MAIL_FROM_ADDRESS must be a valid sender email address.');
        }

        $fromName = config('mail.from.name');
        if (! is_string($fromName) || trim($fromName) === '') {
            $this->addFailure('MAIL_FROM_NAME must be configured.');
        }
    }

    private function checkQueue(): void
    {
        if (config('queue.default') !== 'database') {
            $this->addFailure('QUEUE_CONNECTION must be database.');
        }

        $connection = config('queue.connections.database');
        if (! is_array($connection) || ($connection['driver'] ?? null) !== 'database') {
            $this->addFailure('The database queue connection must be configured.');
        } else {
            $retryAfter = (int) ($connection['retry_after'] ?? 0);
            if ($retryAfter <= 60) {
                $this->addFailure('Queue retry_after must exceed the 60-second worker timeout.');
            }

            if (($connection['after_commit'] ?? false) !== true) {
                $this->addFailure('Queue connection must dispatch jobs after commit.');
            }

            if (! is_string($connection['queue'] ?? null) || trim($connection['queue']) === '') {
                $this->addFailure('Queue name must be configured.');
            }
        }

        if (! in_array(config('queue.failed.driver'), ['database-uuids', 'database'], true)) {
            $this->addFailure('Failed jobs must be stored in the database.');
        }
    }

    private function checkSessionAndCache(): void
    {
        $sessionDriver = config('session.driver');
        if (! is_string($sessionDriver) || in_array($sessionDriver, ['array', 'null', ''], true)) {
            $this->addFailure('SESSION_DRIVER must use a persistent store.');
        }

        if (config('session.secure') !== true) {
            $this->addFailure('SESSION_SECURE_COOKIE must be true in production.');
        }

        if (config('session.http_only') !== true) {
            $this->addFailure('SESSION_HTTP_ONLY must be true.');
        }

        $cacheStore = config('cache.default');
        if (! is_string($cacheStore) || in_array($cacheStore, ['array', 'null', ''], true)) {
            $this->addFailure('CACHE_STORE must use a persistent store.');
        }
    }

    private function checkDatabase(): void
    {
        $name = config('database.default');
        $connection = config("database.connections.{$name}");

        if (! is_string($name) || ! is_array($connection) || ($connection['driver'] ?? null) !== 'pgsql') {
            $this->addFailure('DB_CONNECTION must use the pgsql driver in production.');

            return;
        }

        $dbFailed = false;

        $username = $connection['username'] ?? null;
        if (! is_string($username) || trim($username) === '' || in_array(strtolower($username), ['postgres', 'root'], true)) {
            $this->addFailure('DB_USERNAME must be a dedicated least-privilege role.');
            $dbFailed = true;
        }

        if (! is_string($connection['password'] ?? null) || $connection['password'] === '') {
            $this->addFailure('DB_PASSWORD must be supplied by the deployment environment or secret manager.');
            $dbFailed = true;
        }

        if ($dbFailed) {
            return;
        }

        $inspector = app(ProductionDatabaseInspector::class);

        try {
            $privileged = $inspector->roleIsPrivileged();
        } catch (Throwable $e) {
            $this->addFailure('Database connection check failed.');

            return;
        }

        if ($privileged === null) {
            $this->addFailure('Database role could not be verified.');
        } elseif ($privileged) {
            $this->addFailure('Database role must not have superuser, createdb, or createrole privileges.');
        }

        foreach (['jobs', 'failed_jobs'] as $table) {
            try {
                if (! $inspector->hasTable($table)) {
                    $this->addFailure("Required queue table {$table} is missing; run migrations.");
                }
            } catch (Throwable $e) {
                $this->addFailure('Database schema check failed.');

                return;
            }
        }
    }

    private function addFailure(string $message): void
    {
        $this->failures[] = $message;
    }
}
