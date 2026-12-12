<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitation_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->constrained('invitations')->restrictOnDelete();
            $table->string('token_hash')->unique();
            $table->unsignedInteger('version')->default(1);
            $table->timestamp('expires_at');
            $table->timestamp('used_at')->nullable();
            $table->timestamp('revoked_at')->nullable();
            $table->timestamp('created_at')->useCurrent();
        });

        // Enforce at most one active token per invitation. Expiry is time-based
        // and remains an application check; revoked/used tokens leave the index.
        DB::statement(
            'CREATE UNIQUE INDEX invitation_tokens_active_unique
             ON invitation_tokens (invitation_id)
             WHERE revoked_at IS NULL AND used_at IS NULL'
        );
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_tokens');
    }
};
