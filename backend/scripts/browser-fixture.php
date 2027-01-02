<?php

declare(strict_types=1);

use App\Actions\Invitations\CreateInvitation;
use App\Models\Designer;
use App\Models\Invitation;
use App\Models\InvitationStatus;
use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use App\Support\RegistrationDeadline;
use Database\Seeders\EmailDeliveryStatusSeeder;
use Database\Seeders\GenderOptionSeeder;
use Database\Seeders\InvitationStatusSeeder;
use Database\Seeders\NotificationStatusSeeder;
use Database\Seeders\RoleSeeder;
use Database\Seeders\UserStatusSeeder;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Queue;

$backend = dirname(__DIR__);
require $backend.'/vendor/autoload.php';
$app = require $backend.'/bootstrap/app.php';
$app->make(Kernel::class)->bootstrap();

$options = getopt('', ['confirm-local-sqlite']);

try {
    if (! isset($options['confirm-local-sqlite'])) {
        throw new RuntimeException('Refusing to reset data without --confirm-local-sqlite.');
    }

    if (app()->environment('production')) {
        throw new RuntimeException('Refusing to run browser fixture with APP_ENV=production.');
    }

    if (DB::connection()->getDriverName() !== 'sqlite') {
        throw new RuntimeException('Browser fixture requires a disposable SQLite connection.');
    }

    $database = (string) DB::connection()->getDatabaseName();
    if ($database === '' || $database === ':memory:' || realpath($database) === realpath(database_path('database.sqlite'))) {
        throw new RuntimeException('Browser fixture requires a disposable SQLite file path.');
    }

    Artisan::call('migrate:fresh', ['--force' => true]);

    foreach ([
        RoleSeeder::class,
        UserStatusSeeder::class,
        GenderOptionSeeder::class,
        InvitationStatusSeeder::class,
        EmailDeliveryStatusSeeder::class,
        NotificationStatusSeeder::class,
    ] as $seeder) {
        Artisan::call('db:seed', ['--class' => $seeder, '--force' => true]);
    }

    $adminRole = Role::query()->where('code', 'ADMIN')->firstOrFail();
    $activeStatus = UserStatus::query()->where('code', 'ACTIVE')->firstOrFail();

    $admin = new User([
        'name' => 'Browser Acceptance Admin',
        'email' => 'browser-admin@huntbazaar.test',
        'email_normalized' => 'browser-admin@huntbazaar.test',
        'password' => Hash::make('BrowserAcceptance123!'),
        'role_id' => $adminRole->id,
        'status_id' => $activeStatus->id,
    ]);
    $admin->save();

    foreach ([
        ['name' => 'Chanel', 'slug' => 'chanel', 'normalized_name' => 'chanel', 'is_active' => true],
        ['name' => 'Dior', 'slug' => 'dior', 'normalized_name' => 'dior', 'is_active' => true],
        ['name' => 'Hermès', 'slug' => 'hermes', 'normalized_name' => 'hermes', 'is_active' => true],
        ['name' => 'Hidden Atelier', 'slug' => 'hidden-atelier', 'normalized_name' => 'hidden-atelier', 'is_active' => false],
    ] as $designer) {
        Designer::create([
            'name' => $designer['name'],
            'normalized_name' => $designer['normalized_name'],
            'slug' => $designer['slug'],
            'source_url' => 'https://www.huntstreet.com/designer',
            'source_synced_at' => now(),
            'is_active' => $designer['is_active'],
        ]);
    }

    $deadline = RegistrationDeadline::resolve();
    Queue::fake();

    $sentStatus = InvitationStatus::query()->where('code', 'SENT')->firstOrFail();
    $inviter = app(CreateInvitation::class);
    $invitations = [];

    foreach ([
        'main' => 'browser-main@huntbazaar.test',
        'mobile' => 'browser-mobile@huntbazaar.test',
        'nojs' => 'browser-nojs@huntbazaar.test',
        'zero' => 'browser-zero@huntbazaar.test',
    ] as $key => $email) {
        $issued = $inviter->handle($email, $admin);

        Invitation::query()
            ->whereKey($issued->token->invitation_id)
            ->update(['status_id' => $sentStatus->id]);

        $invitations[$key] = [
            'url' => rtrim((string) config('app.url'), '/').'/invitation/'.$issued->rawToken,
            'email' => $email,
        ];
    }

    echo json_encode([
        'base_url' => rtrim((string) config('app.url'), '/'),
        'deadline_at' => $deadline->toIso8601String(),
        'designers' => ['Chanel', 'Dior', 'Hermès'],
        'invitations' => $invitations,
    ], JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} catch (Throwable $e) {
    fwrite(STDERR, 'ERROR: '.$e->getMessage().PHP_EOL);
    exit(1);
}
