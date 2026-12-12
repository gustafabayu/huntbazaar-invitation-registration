<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('invitation_email_deliveries', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->constrained('invitations')->restrictOnDelete();
            $table->foreignId('status_id')->constrained('email_delivery_statuses')->restrictOnDelete();
            $table->string('recipient_email_snapshot');
            $table->string('message_type')->default('INVITATION');
            $table->string('deduplication_key')->unique();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->string('provider_message_id')->nullable();
            $table->timestamp('scheduled_at')->nullable();
            $table->timestamp('sent_at')->nullable();
            $table->timestamp('last_attempt_at')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestamps();

            $table->index('status_id');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('invitation_email_deliveries');
    }
};
