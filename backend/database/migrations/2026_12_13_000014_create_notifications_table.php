<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registration_id')->constrained('registrations')->restrictOnDelete();
            $table->foreignId('status_id')->constrained('notification_statuses')->restrictOnDelete();
            $table->string('channel')->default('EMAIL');
            $table->string('template_key')->default('HUNTBAZAAR_THANK_YOU');
            $table->string('recipient_email_snapshot');
            $table->string('deduplication_key')->unique();
            $table->timestamp('scheduled_at');
            $table->timestamp('sent_at')->nullable();
            $table->unsignedInteger('attempt_count')->default(0);
            $table->string('provider_message_id')->nullable();
            $table->string('last_error_code')->nullable();
            $table->timestamps();

            $table->index(['status_id', 'scheduled_at']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
