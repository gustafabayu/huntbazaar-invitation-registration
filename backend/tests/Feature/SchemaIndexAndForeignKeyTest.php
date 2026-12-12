<?php

namespace Tests\Feature;

use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class SchemaIndexAndForeignKeyTest extends TestCase
{
    use RefreshDatabase;

    public function test_all_prd_required_indexes_exist(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->markTestSkipped('Index introspection test requires PostgreSQL.');
        }

        // PRD 6.20 index requirements
        $requiredIndexes = [
            'users' => ['email_normalized', 'role_id', 'status_id'],
            'invitations' => ['email_normalized', 'status_id', 'created_at'],
            'invitation_tokens' => ['token_hash', 'invitation_id'],
            'invitation_email_deliveries' => ['invitation_id', 'status_id'],
            'designers' => ['normalized_name', 'is_active'],
            'registrations' => ['invitation_id', 'registration_code', 'registered_at'],
            'registration_designer' => ['registration_id', 'designer_id'],
            'notifications' => ['deduplication_key', 'status_id'],
            'audit_logs' => ['resource_type'],
        ];

        foreach ($requiredIndexes as $table => $columns) {
            foreach ($columns as $column) {
                $hasIndex = DB::select('
                    SELECT 1
                    FROM pg_indexes
                    WHERE tablename = ? AND indexdef LIKE ?
                ', [$table, "%$column%"]);

                $this->assertNotEmpty(
                    $hasIndex,
                    "PRD 6.20 requires index on {$table}.{$column}"
                );
            }
        }
    }

    public function test_audit_logs_actor_fk_uses_null_on_delete(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->markTestSkipped('FK behavior introspection test requires PostgreSQL.');
        }

        $fkBehavior = DB::selectOne("
            SELECT confdeltype
            FROM pg_constraint
            WHERE conname LIKE '%audit_logs_actor_user_id%'
              AND contype = 'f'
        ");

        $this->assertNotNull($fkBehavior, 'audit_logs.actor_user_id FK not found');
        $this->assertSame('n', $fkBehavior->confdeltype, 'audit_logs.actor_user_id should use SET NULL on delete per PRD 6.21');
    }

    public function test_all_product_fks_use_restrict_on_delete_except_audit_actor(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->markTestSkipped('FK behavior introspection test requires PostgreSQL.');
        }

        $allFks = DB::select("
            SELECT con.conname AS conname, con.confdeltype AS confdeltype
            FROM pg_constraint con
            JOIN pg_class rel ON rel.oid = con.conrelid
            WHERE con.contype = 'f'
              AND rel.relname IN (
                  'users', 'invitations', 'invitation_tokens',
                  'invitation_email_deliveries', 'registrations',
                  'registration_designer', 'notifications', 'audit_logs'
              )
              AND con.conname <> 'audit_logs_actor_user_id_foreign'
        ");

        $this->assertNotEmpty($allFks, 'Expected product foreign keys to exist');

        foreach ($allFks as $fk) {
            $this->assertSame(
                'r',
                $fk->confdeltype,
                "FK {$fk->conname} should use RESTRICT on delete per PRD 6.21"
            );
        }
    }

    public function test_composite_indexes_exist_for_queries(): void
    {
        $driver = DB::connection()->getDriverName();

        if ($driver === 'sqlite') {
            $this->markTestSkipped('Composite index test requires PostgreSQL.');
        }

        // PRD 6.20 composite indexes
        $composites = [
            'notifications' => ['status_id', 'scheduled_at'],
            'audit_logs' => ['resource_type', 'resource_id', 'created_at'],
        ];

        foreach ($composites as $table => $columns) {
            $indexDef = DB::select('
                SELECT indexdef
                FROM pg_indexes
                WHERE tablename = ?
                  AND indexdef LIKE ?
            ', [$table, '%'.implode('%', $columns).'%']);

            $this->assertNotEmpty(
                $indexDef,
                "PRD 6.20 requires composite index on {$table}(".implode(', ', $columns).')'
            );
        }
    }
}
