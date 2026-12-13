<?php

namespace App\Console\Commands;

use App\Models\Role;
use App\Models\User;
use App\Models\UserStatus;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\Rules\Password;

class BootstrapAdmin extends Command
{
    protected $signature = 'huntbazaar:bootstrap-admin
                            {--name= : Admin full name}
                            {--email= : Admin email address}
                            {--password= : Admin password (prompted if omitted)}';

    protected $description = 'Create the initial admin user with ADMIN role and ACTIVE status';

    public function handle(): int
    {
        $this->info('HUNTBAZAAR Admin Bootstrap');
        $this->newLine();

        $name = $this->option('name') ?: $this->ask('Admin name');
        $email = $this->option('email') ?: $this->ask('Admin email');
        $password = $this->option('password') ?: $this->secret('Admin password');

        $validator = Validator::make([
            'name' => $name,
            'email' => $email,
            'password' => $password,
        ], [
            'name' => ['required', 'string', 'max:255'],
            'email' => ['required', 'string', 'email', 'max:255'],
            'password' => ['required', 'string', Password::min(8)],
        ]);

        if ($validator->fails()) {
            foreach ($validator->errors()->all() as $error) {
                $this->error($error);
            }

            return self::FAILURE;
        }

        $emailNormalized = strtolower(trim($email));

        if (User::where('email_normalized', $emailNormalized)->exists()) {
            $this->error("User with email {$emailNormalized} already exists.");

            return self::FAILURE;
        }

        $adminRole = Role::where('code', 'ADMIN')->first();
        $activeStatus = UserStatus::where('code', 'ACTIVE')->first();

        if (! $adminRole || ! $activeStatus) {
            $this->error('Required lookup data missing. Run migrations and seeders first.');

            return self::FAILURE;
        }

        $user = User::create([
            'name' => $name,
            'email' => $email,
            'email_normalized' => $emailNormalized,
            'password' => Hash::make($password),
            'role_id' => $adminRole->id,
            'status_id' => $activeStatus->id,
        ]);

        $this->info("Admin user created successfully: {$user->email}");
        $this->info("User ID: {$user->id}");
        $this->newLine();

        return self::SUCCESS;
    }
}
