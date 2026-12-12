<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * PRD 6.20 index requirements. PostgreSQL does not auto-index foreign
     * key columns, so each FK lookup path needs an explicit index.
     */
    private array $indexes = [
        'users' => ['role_id', 'status_id'],
        'invitations' => ['status_id', 'invited_by_user_id'],
        'invitation_tokens' => ['invitation_id'],
        'invitation_email_deliveries' => ['invitation_id'],
        'registrations' => ['gender_option_id'],
        'registration_designer' => ['designer_id'],
        'notifications' => ['registration_id'],
        'audit_logs' => ['actor_user_id'],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($columns) {
                foreach ($columns as $column) {
                    $blueprint->index($column);
                }
            });
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes) as $table => $columns) {
            Schema::table($table, function (Blueprint $blueprint) use ($table, $columns) {
                foreach (array_reverse($columns) as $column) {
                    $blueprint->dropIndex("{$table}_{$column}_index");
                }
            });
        }
    }
};
