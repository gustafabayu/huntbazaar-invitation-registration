<?php

declare(strict_types=1);

use App\Actions\Registrations\RegisterInvitee;
use App\Exceptions\AlreadyRegisteredException;
use App\Exceptions\RegistrationDeadlinePassedException;
use App\Models\Designer;
use App\Models\GenderOption;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Services\InvitationTokenService;
use App\Support\RegistrationDeadline;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;

$backend = dirname(__DIR__);
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$options = getopt('', ['url:', 'burst:', 'same:', 'dataset:', 'samples:', 'worker:', 'at:', 'help']);

if ($options === false) {
    fwrite(STDERR, 'Unable to parse options.'.PHP_EOL);
    exit(1);
}

if (isset($options['help'])) {
    printUsage();
    exit(0);
}

if (isset($options['worker'])) {
    exit(runWorker((int) $options['worker'], (float) ($options['at'] ?? 0)));
}

$state = [];

try {
    $url = rtrim((string) ($options['url'] ?? ''), '/');
    if ($url === '' || ! str_starts_with($url, 'http://') && ! str_starts_with($url, 'https://')) {
        throw new InvalidArgumentException('--url=http://host:port is required.');
    }

    $burst = positiveInt($options, 'burst', 8, 100);
    $same = positiveInt($options, 'same', 8, 100);
    if ($same < 2) {
        throw new InvalidArgumentException('--same must be at least 2 to test a same-invitation race.');
    }
    $dataset = positiveInt($options, 'dataset', 60, 10000);
    $samples = positiveInt($options, 'samples', 8, 13);

    if (app()->environment('production')) {
        throw new RuntimeException('Refusing to run load tests with APP_ENV=production.');
    }

    if (DB::connection()->getDriverName() !== 'pgsql') {
        throw new RuntimeException('Load/burst tests require the PostgreSQL connection (row-lock semantics).');
    }

    $exitCode = runLoadTest($url, $burst, $same, $dataset, $samples, $state);
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: '.$e->getMessage().PHP_EOL);
    $exitCode = 1;
} finally {
    cleanup($state);
}

exit($exitCode ?? 1);

function runWorker(int $invitationId, float $startAt): int
{
    if ($startAt > microtime(true)) {
        time_sleep_until($startAt);
    }

    $invitation = Invitation::query()->findOrFail($invitationId);
    $gender = GenderOption::query()->where('is_active', true)->orderBy('id')->firstOrFail();
    $designer = Designer::query()->where('is_active', true)->orderBy('id')->firstOrFail();

    $start = hrtime(true);
    try {
        app(RegisterInvitee::class)->handle($invitation, [
            'full_name' => 'Load Test Invitee',
            'birth_date' => '1995-05-21',
            'gender_option_id' => $gender->getKey(),
            'designers' => [$designer->getKey()],
        ]);
        $outcome = 'registered';
    } catch (AlreadyRegisteredException) {
        $outcome = 'already_registered';
    } catch (RegistrationDeadlinePassedException) {
        $outcome = 'deadline_passed';
    } catch (Throwable $e) {
        $outcome = 'error';
        fwrite(STDERR, $e::class.': '.$e->getMessage().PHP_EOL);
    }

    echo json_encode([
        'outcome' => $outcome,
        'ms' => (hrtime(true) - $start) / 1e6,
    ]).PHP_EOL;

    return $outcome === 'error' ? 1 : 0;
}

/**
 * @param  array<string, mixed>  $state
 */
function runLoadTest(string $url, int $burst, int $same, int $dataset, int $samples, array &$state): int
{
    $tag = 'loadtest-'.bin2hex(random_bytes(4));
    $state['tag'] = $tag;
    $state['audit_mark'] = (int) (DB::table('audit_logs')->max('id') ?? 0);
    $state['job_mark'] = (int) (DB::table('jobs')->max('id') ?? 0);
    $state['session_ids'] = DB::table('sessions')->pluck('id')->all();
    $state['cache_keys'] = DB::table('cache')->pluck('key')->all();

    $adminRole = Role::query()->where('code', 'ADMIN')->first();
    $activeStatus = UserStatus::query()->where('code', 'ACTIVE')->first();
    $statuses = InvitationStatus::query()->pluck('id', 'code');
    $gender = GenderOption::query()->where('is_active', true)->orderBy('id')->first();
    $designer = Designer::query()->where('is_active', true)->orderBy('id')->first();
    $designerCount = (int) Designer::query()->where('is_active', true)->count();

    if ($adminRole === null || $activeStatus === null || $gender === null || $designer === null
        || ! $statuses->has('SENT') || ! $statuses->has('OPENED') || ! $statuses->has('REGISTERED')) {
        throw new RuntimeException('Load-test database is not prepared: run migrate and db:seed (lookups, designers) first.');
    }

    if (RegistrationDeadline::resolve()->lte(now())) {
        throw new RuntimeException('Registration deadline has passed for this environment; load-test setup requires an open test deadline.');
    }

    $adminEmail = $tag.'-admin@example.com';
    $adminPassword = 'load-test-password-123';
    $admin = User::create([
        'name' => 'Load Test Admin',
        'email' => $adminEmail,
        'email_normalized' => $adminEmail,
        'password' => $adminPassword,
        'role_id' => $adminRole->getKey(),
        'status_id' => $activeStatus->getKey(),
    ]);
    $state['admin_id'] = $admin->getKey();

    $now = now();
    $datasetRows = [];
    $datasetIdCodes = ['PENDING_SEND', 'SENT', 'OPENED', 'EXPIRED', 'REVOKED'];
    for ($i = 0; $i < $dataset; $i++) {
        $email = sprintf('%s-dataset-%05d@example.com', $tag, $i);
        $code = $datasetIdCodes[$i % count($datasetIdCodes)];
        $datasetRows[] = [
            'email' => $email,
            'email_normalized' => $email,
            'status_id' => $statuses[$code],
            'invited_by_user_id' => $admin->getKey(),
            'created_at' => $now,
            'updated_at' => $now,
        ];
        if (count($datasetRows) === 500) {
            DB::table('invitations')->insert($datasetRows);
            $datasetRows = [];
        }
    }
    if ($datasetRows !== []) {
        DB::table('invitations')->insert($datasetRows);
    }

    $tokens = app(InvitationTokenService::class);
    $makeInvitation = function (string $suffix, string $code, bool $withToken) use ($tag, $admin, $statuses, $tokens): array {
        $email = $tag.'-'.$suffix.'@example.com';
        $invitation = Invitation::create([
            'email' => $email,
            'email_normalized' => $email,
            'status_id' => $statuses[$code],
            'invited_by_user_id' => $admin->getKey(),
        ]);

        return [$invitation, $withToken ? $tokens->issue($invitation, now()->addDay())->rawToken : null];
    };

    // Distinct-invitation burst pool.
    $burstPool = [];
    for ($i = 0; $i < $burst; $i++) {
        [$invitation] = $makeInvitation('burst-'.$i, 'SENT', true);
        $burstPool[] = $invitation->getKey();
    }

    // Same-invitation race pool.
    [$raceInvitation] = $makeInvitation('race', 'SENT', true);
    $raceInvitationId = $raceInvitation->getKey();

    // HTTP invitation page latency sample reuses one open invitation.
    [, $getToken] = $makeInvitation('get', 'SENT', true);

    // HTTP registration POST: one warm-up plus distinct-invitation samples.
    [$postWarmupInvitation, $postWarmupToken] = $makeInvitation('post-warmup', 'SENT', true);
    $postWarmup = ['invitation_id' => $postWarmupInvitation->getKey(), 'token' => $postWarmupToken];
    $postPool = [];
    for ($i = 0; $i < $samples; $i++) {
        [$invitation, $rawToken] = $makeInvitation('post-'.$i, 'SENT', true);
        $postPool[] = ['invitation_id' => $invitation->getKey(), 'token' => $rawToken];
    }

    $invitationPath = trim((string) config('huntbazaar.invitation.path'), '/');
    $invitationUrl = fn (string $rawToken): string => $url.'/'.$invitationPath.'/'.$rawToken;

    echo 'Load test target: '.$url.PHP_EOL;
    echo 'Database driver: '.DB::connection()->getDriverName().' (search_path='.(string) config('database.connections.pgsql.search_path').')'.PHP_EOL;
    echo sprintf(
        'Parameters (technical test parameters, not approved capacity): burst=%d same=%d dataset=%d samples=%d designers=%d%s',
        $burst, $same, $dataset, $samples, $designerCount, PHP_EOL
    );
    echo 'Fixture tag: '.$tag.PHP_EOL;

    $failed = false;

    // HTTP: admin login first while the shared per-IP throttle counter is fresh,
    // then admin invitation list latency on the dataset.
    $adminJar = tempnam(sys_get_temp_dir(), 'loadtest-admin-');
    if ($adminJar === false) {
        throw new RuntimeException('Unable to create admin cookie file.');
    }
    try {
        $loginPage = httpRequest('GET', $url.'/admin/login', ['cookiejar' => $adminJar, 'cookiefile' => $adminJar]);
        assertStatus($loginPage, 200, 'GET admin login');
        $csrf = extractCsrf($loginPage['body']);
        if ($csrf === null) {
            throw new RuntimeException('Admin login CSRF token not found.');
        }
        $loginPost = httpRequest('POST', $url.'/admin/login', [
            'cookiejar' => $adminJar,
            'cookiefile' => $adminJar,
            'form' => ['_token' => $csrf, 'email' => $adminEmail, 'password' => $adminPassword],
        ]);
        if (! in_array($loginPost['status'], [302, 303], true)) {
            throw new RuntimeException('Admin login failed with HTTP '.$loginPost['status'].'.');
        }

        $warmup = httpRequest('GET', $url.'/admin/invitations', [
            'cookiejar' => $adminJar,
            'cookiefile' => $adminJar,
        ]);
        assertStatus($warmup, 200, 'Warm-up GET admin invitations');

        $adminLatencies = [];
        for ($i = 0; $i < $samples; $i++) {
            $response = httpRequest('GET', $url.'/admin/invitations', [
                'cookiejar' => $adminJar,
                'cookiefile' => $adminJar,
            ]);
            assertStatus($response, 200, 'GET admin invitations');
            if (! str_contains($response['body'], $tag)) {
                throw new RuntimeException('Admin invitation list did not render the load-test dataset.');
            }
            $adminLatencies[] = $response['ms'];
        }
        $failed = reportHttpMetric(
            'Admin invitation list GET (dataset '.$dataset.' invitations)',
            summarize($adminLatencies),
            1000,
            $failed
        );
    } finally {
        @unlink($adminJar);
    }

    // HTTP: public invitation page latency (includes the full active designer catalog).
    // One warm-up request is excluded from samples so first-hit compile/boot is not p95.
    $warmup = httpRequest('GET', $invitationUrl($getToken));
    assertStatus($warmup, 200, 'Warm-up GET invitation page');

    $getLatencies = [];
    for ($i = 0; $i < $samples; $i++) {
        $response = httpRequest('GET', $invitationUrl($getToken));
        assertStatus($response, 200, 'GET invitation page');
        $getLatencies[] = $response['ms'];
    }
    $failed = reportHttpMetric(
        'Public invitation page GET (catalog '.$designerCount.' designers)',
        summarize($getLatencies),
        800,
        $failed
    );

    // HTTP: registration POST latency on distinct invitations. One warm-up POST
    // is excluded before sampling.
    $submitRegistration = function (array $entry) use ($invitationUrl, $gender, $designer): float {
        $cookieFile = tempnam(sys_get_temp_dir(), 'loadtest-post-');
        if ($cookieFile === false) {
            throw new RuntimeException('Unable to create registration cookie file.');
        }
        try {
            $page = httpRequest('GET', $invitationUrl($entry['token']), [
                'cookiejar' => $cookieFile,
                'cookiefile' => $cookieFile,
            ]);
            assertStatus($page, 200, 'GET invitation form');
            $csrf = extractCsrf($page['body']);
            if ($csrf === null) {
                throw new RuntimeException('Registration CSRF token not found.');
            }

            $post = httpRequest('POST', $invitationUrl($entry['token']), [
                'cookiejar' => $cookieFile,
                'cookiefile' => $cookieFile,
                'form' => [
                    '_token' => $csrf,
                    'full_name' => 'Load Test Invitee',
                    'birth_date' => '1995-05-21',
                    'gender_option_id' => $gender->getKey(),
                    'designers' => [$designer->getKey()],
                ],
            ]);
            if (! in_array($post['status'], [302, 303], true)) {
                throw new RuntimeException('Registration POST failed with HTTP '.$post['status'].'.');
            }
            if (DB::table('registrations')->where('invitation_id', $entry['invitation_id'])->count() !== 1) {
                throw new RuntimeException('Registration POST did not persist exactly one registration.');
            }

            return $post['ms'];
        } finally {
            @unlink($cookieFile);
        }
    };

    $submitRegistration($postWarmup);

    $postLatencies = [];
    foreach ($postPool as $entry) {
        $postLatencies[] = $submitRegistration($entry);
    }
    $failed = reportHttpMetric(
        'Registration POST ('.$samples.' distinct invitations)',
        summarize($postLatencies),
        1000,
        $failed
    );

    // Burst: distinct invitations registered concurrently by separate PHP processes.
    $distinctStart = microtime(true) + 2.0;
    $distinctResults = spawnWorkers($burstPool, $distinctStart);
    $outcomes = array_count_values(array_column($distinctResults, 'outcome'));
    if (($outcomes['registered'] ?? 0) !== $burst || count($outcomes) !== 1) {
        throw new RuntimeException('Distinct-invitation burst failed: '.json_encode($outcomes));
    }
    $distinctRegistrations = DB::table('registrations')->whereIn('invitation_id', $burstPool)->count();
    $distinctCodes = DB::table('registrations')->whereIn('invitation_id', $burstPool)->distinct()->count('registration_code');
    $distinctNotifications = DB::table('notifications')
        ->join('registrations', 'registrations.id', '=', 'notifications.registration_id')
        ->whereIn('registrations.invitation_id', $burstPool)
        ->count();
    if ($distinctRegistrations !== $burst || $distinctCodes !== $burst || $distinctNotifications !== $burst) {
        throw new RuntimeException('Distinct-invitation burst invariants failed.');
    }
    $distinctStats = summarize(array_map(static fn (array $r): float => $r['ms'], $distinctResults));
    echo sprintf(
        'Burst distinct invitations (%d concurrent processes): PASS actions registered=%d registrations=%d notifications=%d unique_codes=%d action_p50=%.1fms action_p95=%.1fms max=%.1fms%s',
        $burst, $outcomes['registered'], $distinctRegistrations, $distinctNotifications, $distinctCodes,
        $distinctStats['p50'], $distinctStats['p95'], $distinctStats['max'], PHP_EOL
    );

    // Burst: all processes race to register the same invitation; row lock + unique FK must allow one winner.
    $raceStart = microtime(true) + 2.0;
    $raceResults = spawnWorkers(array_fill(0, $same, $raceInvitationId), $raceStart);
    $raceOutcomes = array_count_values(array_column($raceResults, 'outcome'));
    $raceRegistrations = DB::table('registrations')->where('invitation_id', $raceInvitationId)->count();
    $raceNotifications = DB::table('notifications')
        ->join('registrations', 'registrations.id', '=', 'notifications.registration_id')
        ->where('registrations.invitation_id', $raceInvitationId)
        ->count();
    $raceUsedTokens = DB::table('invitation_tokens')
        ->where('invitation_id', $raceInvitationId)
        ->whereNotNull('used_at')
        ->count();
    $raceStatus = DB::table('invitations')
        ->join('invitation_statuses', 'invitation_statuses.id', '=', 'invitations.status_id')
        ->where('invitations.id', $raceInvitationId)
        ->value('invitation_statuses.code');
    if (($raceOutcomes['registered'] ?? 0) !== 1
        || ($raceOutcomes['already_registered'] ?? 0) !== $same - 1
        || count($raceOutcomes) !== 2
        || $raceRegistrations !== 1
        || $raceNotifications !== 1
        || $raceUsedTokens !== 1
        || $raceStatus !== 'REGISTERED') {
        throw new RuntimeException('Same-invitation burst invariants failed: '.json_encode($raceOutcomes));
    }
    $raceStats = summarize(array_map(static fn (array $r): float => $r['ms'], $raceResults));
    echo sprintf(
        'Burst same invitation (%d concurrent processes): PASS outcomes registered=1 already_registered=%d registrations=1 notifications=1 used_tokens=1 status=REGISTERED action_p50=%.1fms action_p95=%.1fms max=%.1fms%s',
        $same, $same - 1, $raceStats['p50'], $raceStats['p95'], $raceStats['max'], PHP_EOL
    );

    echo $failed ? 'Overall: FAIL'.PHP_EOL : 'Overall: PASS'.PHP_EOL;

    return $failed ? 1 : 0;
}

/**
 * @param  array{p50: float, p95: float, max: float, n: int}  $stats
 */
function reportHttpMetric(string $name, array $stats, int $targetMs, bool $failed): bool
{
    $passed = $stats['p95'] <= $targetMs;
    echo sprintf(
        'HTTP %s: %s p50=%.1fms p95=%.1fms max=%.1fms (n=%d, target p95<=%dms)%s',
        $name,
        $passed ? 'PASS' : 'FAIL',
        $stats['p50'],
        $stats['p95'],
        $stats['max'],
        $stats['n'],
        $targetMs,
        PHP_EOL
    );

    return $failed || ! $passed;
}

/**
 * @param  list<int>  $invitationIds
 * @return list<array{outcome: string, ms: float, invitation_id: int, exit: int}>
 */
function spawnWorkers(array $invitationIds, float $startAt): array
{
    $processes = [];
    foreach ($invitationIds as $invitationId) {
        $command = phpCommand([__FILE__, '--worker='.$invitationId, '--at='.sprintf('%.6F', $startAt)]);
        $descriptors = [
            0 => ['pipe', 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $process = proc_open($command, $descriptors, $pipes, null, null, ['bypass_shell' => true]);
        if (! is_resource($process)) {
            throw new RuntimeException('Unable to spawn load-test worker process.');
        }
        fclose($pipes[0]);
        $processes[] = ['process' => $process, 'pipes' => $pipes, 'invitation_id' => $invitationId];
    }

    $results = [];
    foreach ($processes as $entry) {
        $stdout = stream_get_contents($entry['pipes'][1]) ?: '';
        fclose($entry['pipes'][1]);
        $stderr = stream_get_contents($entry['pipes'][2]) ?: '';
        fclose($entry['pipes'][2]);
        $exit = proc_close($entry['process']);

        $decoded = null;
        foreach (array_reverse(explode("\n", trim($stdout))) as $line) {
            $candidate = json_decode(trim($line), true);
            if (is_array($candidate) && isset($candidate['outcome'], $candidate['ms'])) {
                $decoded = $candidate;
                break;
            }
        }
        if ($decoded === null) {
            throw new RuntimeException('Load-test worker returned invalid output (exit '.$exit.'): '.trim($stdout.' '.$stderr));
        }
        $decoded['invitation_id'] = $entry['invitation_id'];
        $decoded['exit'] = $exit;
        $results[] = $decoded;
    }

    return $results;
}

/**
 * @param  list<string>  $args
 * @return list<string>
 */
function phpCommand(array $args): array
{
    $command = [PHP_BINARY];
    if (PHP_OS_FAMILY === 'Windows') {
        $extensionDir = rtrim((string) ini_get('extension_dir'), '\\/');
        foreach (['pdo_pgsql', 'pgsql'] as $extension) {
            $file = $extensionDir.DIRECTORY_SEPARATOR.'php_'.$extension.'.dll';
            if (extension_loaded($extension) && is_file($file)) {
                $command[] = '-d';
                $command[] = 'extension='.$file;
            }
        }
    }

    return array_merge($command, $args);
}

/**
 * @param  list<float>  $values
 * @return array{p50: float, p95: float, max: float, n: int}
 */
function summarize(array $values): array
{
    if ($values === []) {
        throw new RuntimeException('No latency samples were collected.');
    }
    sort($values);

    return [
        'p50' => percentile($values, 0.50),
        'p95' => percentile($values, 0.95),
        'max' => $values[count($values) - 1],
        'n' => count($values),
    ];
}

/**
 * Nearest-rank percentile over an ascending list.
 *
 * @param  list<float>  $sorted
 */
function percentile(array $sorted, float $p): float
{
    $rank = (int) ceil($p * count($sorted));
    $index = max(0, min(count($sorted) - 1, $rank - 1));

    return $sorted[$index];
}

/**
 * @param  array<string, mixed>  $options
 */
function positiveInt(array $options, string $key, int $default, int $max): int
{
    $raw = $options[$key] ?? null;
    if ($raw === null) {
        return $default;
    }
    if (filter_var($raw, FILTER_VALIDATE_INT) === false || (int) $raw < 1 || (int) $raw > $max) {
        throw new InvalidArgumentException("--{$key} must be an integer between 1 and {$max}.");
    }

    return (int) $raw;
}

/**
 * @param  array<string, mixed>  $options
 * @return array{status: int, ms: float, body: string}
 */
function httpRequest(string $method, string $url, array $options = []): array
{
    $ch = curl_init($url);
    if ($ch === false) {
        throw new RuntimeException('Unable to initialize curl.');
    }

    $curlOptions = [
        CURLOPT_RETURNTRANSFER => true,
        CURLOPT_FOLLOWLOCATION => false,
        CURLOPT_TIMEOUT => 30,
        CURLOPT_CUSTOMREQUEST => $method,
        CURLOPT_HTTPHEADER => ['Accept: text/html'],
    ];
    if (isset($options['cookiejar'])) {
        $curlOptions[CURLOPT_COOKIEJAR] = $options['cookiejar'];
    }
    if (isset($options['cookiefile'])) {
        $curlOptions[CURLOPT_COOKIEFILE] = $options['cookiefile'];
    }
    if ($method === 'POST') {
        $curlOptions[CURLOPT_POSTFIELDS] = http_build_query($options['form'] ?? []);
    }

    curl_setopt_array($ch, $curlOptions);
    $start = hrtime(true);
    $body = curl_exec($ch);
    $ms = (hrtime(true) - $start) / 1e6;
    $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
    $error = curl_error($ch);
    curl_close($ch);

    if ($body === false) {
        throw new RuntimeException('HTTP request failed for '.$method.' '.$url.': '.$error);
    }

    return ['status' => $status, 'ms' => $ms, 'body' => (string) $body];
}

/**
 * @param  array{status: int, ms: float, body: string}  $response
 */
function assertStatus(array $response, int $expected, string $label): void
{
    if ($response['status'] !== $expected) {
        throw new RuntimeException($label.' returned HTTP '.$response['status'].', expected '.$expected.'.');
    }
}

function extractCsrf(string $html): ?string
{
    if (preg_match('/name="_token"\s+value="([^"]+)"/', $html, $matches) === 1) {
        return $matches[1];
    }
    if (preg_match('/value="([^"]+)"\s+name="_token"/', $html, $matches) === 1) {
        return $matches[1];
    }

    return null;
}

/**
 * @param  array<string, mixed>  $state
 */
function cleanup(array &$state): void
{
    if (! isset($state['tag'])) {
        return;
    }

    try {
        $invitationIds = DB::table('invitations')
            ->where('email_normalized', 'like', $state['tag'].'%')
            ->pluck('id');
        $registrationIds = DB::table('registrations')
            ->whereIn('invitation_id', $invitationIds)
            ->pluck('id');

        DB::table('registration_designer')->whereIn('registration_id', $registrationIds)->delete();
        DB::table('notifications')->whereIn('registration_id', $registrationIds)->delete();
        DB::table('registrations')->whereIn('invitation_id', $invitationIds)->delete();
        DB::table('invitation_email_deliveries')->whereIn('invitation_id', $invitationIds)->delete();
        DB::table('invitation_tokens')->whereIn('invitation_id', $invitationIds)->delete();
        DB::table('audit_logs')->where('id', '>', $state['audit_mark'] ?? 0)->delete();
        DB::table('jobs')->where('id', '>', $state['job_mark'] ?? 0)->delete();
        $preSessions = $state['session_ids'] ?? [];
        if ($preSessions === []) {
            DB::table('sessions')->delete();
        } else {
            DB::table('sessions')->whereNotIn('id', $preSessions)->delete();
        }
        $preCacheKeys = $state['cache_keys'] ?? [];
        if ($preCacheKeys === []) {
            DB::table('cache')->delete();
        } else {
            DB::table('cache')->whereNotIn('key', $preCacheKeys)->delete();
        }
        DB::table('invitations')->whereIn('id', $invitationIds)->delete();
        if (isset($state['admin_id'])) {
            DB::table('users')->where('id', $state['admin_id'])->delete();
        }

        echo 'Cleanup: removed '.$invitationIds->count().' load-test invitations and related rows.'.PHP_EOL;
    } catch (Throwable $e) {
        fwrite(STDERR, 'Cleanup warning: '.$e->getMessage().PHP_EOL);
    }
}

function printUsage(): void
{
    echo <<<'TXT'
Usage:
  php scripts/load-test.php --url=http://127.0.0.1:8000 [--burst=8] [--same=8] [--dataset=60] [--samples=8]

Runs against an already-running local/test application instance using the same
PostgreSQL database (configured via .env / environment, including DB_SEARCH_PATH).

Options are technical test parameters, not approved production capacity:
  --burst=N    Concurrent worker processes registering distinct invitations (1-100)
  --same=N     Concurrent worker processes racing on one invitation (2-100)
  --dataset=N  Invitations inserted for admin-list latency (1-10000)
  --samples=N  HTTP latency samples per endpoint (1-13; keeps shared route throttle clear)

The run creates uniquely tagged fixtures and removes them on exit. It refuses
APP_ENV=production and non-PostgreSQL connections. Exit 0 only when PRD 12.1
initial p95 targets pass and both burst invariants hold.

TXT;
}
