<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('users', function (Blueprint $table) {
            $table->string('email_normalized')->unique();
            $table->foreignId('role_id')->constrained('roles')->restrictOnDelete();
            $table->foreignId('status_id')->constrained('user_statuses')->restrictOnDelete();
            $table->timestamp('last_login_at')->nullable();
        });
    }

    public function down(): void
    {
        $sqlite = DB::connection()->getDriverName() === 'sqlite';

        Schema::table('users', function (Blueprint $table) use ($sqlite) {
            if (! $sqlite) {
                // SQLite cannot drop a foreign key; dropping the columns handles it there.
                $table->dropForeign(['role_id']);
                $table->dropForeign(['status_id']);
            }

            $table->dropUnique(['email_normalized']);
            $table->dropColumn(['email_normalized', 'role_id', 'status_id', 'last_login_at']);
        });
    }
};
