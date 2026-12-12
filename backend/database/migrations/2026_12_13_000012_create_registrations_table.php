<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registrations', function (Blueprint $table) {
            $table->id();
            $table->foreignId('invitation_id')->unique()->constrained('invitations')->restrictOnDelete();
            $table->string('registration_code')->unique();
            $table->string('full_name');
            $table->date('birth_date');
            $table->foreignId('gender_option_id')->constrained('gender_options')->restrictOnDelete();
            $table->timestamp('registered_at');
            $table->timestamps();

            $table->index('registered_at');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registrations');
    }
};
