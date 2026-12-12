<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            // SQLite requires table recreation to modify FK behavior
            DB::statement('PRAGMA foreign_keys = OFF');

            DB::statement('
                CREATE TABLE audit_logs_new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    actor_user_id INTEGER,
                    action TEXT NOT NULL,
                    resource_type TEXT NOT NULL,
                    resource_id TEXT NOT NULL,
                    outcome TEXT NOT NULL,
                    reason TEXT,
                    correlation_id TEXT NOT NULL,
                    metadata_redacted TEXT,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
                    FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE SET NULL
                )
            ');

            DB::statement('CREATE INDEX audit_logs_resource_composite ON audit_logs_new(resource_type, resource_id, created_at)');

            DB::statement('INSERT INTO audit_logs_new SELECT * FROM audit_logs');
            DB::statement('DROP TABLE audit_logs');
            DB::statement('ALTER TABLE audit_logs_new RENAME TO audit_logs');

            DB::statement('PRAGMA foreign_keys = ON');
        } else {
            // PostgreSQL can alter FK in place
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->dropForeign(['actor_user_id']);
            });

            Schema::table('audit_logs', function (Blueprint $table) {
                $table->foreign('actor_user_id')->references('id')->on('users')->nullOnDelete();
            });
        }
    }

    public function down(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            DB::statement('PRAGMA foreign_keys = OFF');

            DB::statement('
                CREATE TABLE audit_logs_new (
                    id INTEGER PRIMARY KEY AUTOINCREMENT NOT NULL,
                    actor_user_id INTEGER,
                    action TEXT NOT NULL,
                    resource_type TEXT NOT NULL,
                    resource_id TEXT NOT NULL,
                    outcome TEXT NOT NULL,
                    reason TEXT,
                    correlation_id TEXT NOT NULL,
                    metadata_redacted TEXT,
                    created_at TIMESTAMP DEFAULT CURRENT_TIMESTAMP NOT NULL,
                    FOREIGN KEY (actor_user_id) REFERENCES users(id) ON DELETE RESTRICT
                )
            ');

            DB::statement('CREATE INDEX audit_logs_resource_composite ON audit_logs_new(resource_type, resource_id, created_at)');

            DB::statement('INSERT INTO audit_logs_new SELECT * FROM audit_logs');
            DB::statement('DROP TABLE audit_logs');
            DB::statement('ALTER TABLE audit_logs_new RENAME TO audit_logs');

            DB::statement('PRAGMA foreign_keys = ON');
        } else {
            Schema::table('audit_logs', function (Blueprint $table) {
                $table->dropForeign(['actor_user_id']);
            });

            Schema::table('audit_logs', function (Blueprint $table) {
                $table->foreign('actor_user_id')->references('id')->on('users')->restrictOnDelete();
            });
        }
    }
};
