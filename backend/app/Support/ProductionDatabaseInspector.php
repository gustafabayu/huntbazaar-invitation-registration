<?php

namespace App\Support;

use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/**
 * Live checks for the production configuration command. Kept behind a small
 * class so tests can substitute the PostgreSQL role/schema lookup.
 */
class ProductionDatabaseInspector
{
    public function roleIsPrivileged(): ?bool
    {
        $role = DB::selectOne(
            'select current_user as role_name, r.rolsuper, r.rolcreatedb, r.rolcreaterole from pg_roles r where r.rolname = current_user'
        );

        if ($role === null) {
            return null;
        }

        return (bool) ($role->rolsuper || $role->rolcreatedb || $role->rolcreaterole);
    }

    public function hasTable(string $table): bool
    {
        return Schema::hasTable($table);
    }
}
