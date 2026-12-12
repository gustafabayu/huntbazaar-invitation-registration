<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('designers', function (Blueprint $table) {
            $table->id();
            $table->string('name');
            $table->string('normalized_name');
            $table->string('slug')->nullable();
            $table->string('source_name')->default('HuntStreet');
            $table->string('source_url');
            $table->timestamp('source_synced_at');
            $table->boolean('is_active')->default(true);
            $table->timestamps();

            $table->index('normalized_name');
            $table->index('is_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('designers');
    }
};
