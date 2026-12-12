<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('registration_designer', function (Blueprint $table) {
            $table->id();
            $table->foreignId('registration_id')->constrained('registrations')->restrictOnDelete();
            $table->foreignId('designer_id')->constrained('designers')->restrictOnDelete();
            $table->timestamp('created_at')->useCurrent();

            $table->unique(['registration_id', 'designer_id']);
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('registration_designer');
    }
};
