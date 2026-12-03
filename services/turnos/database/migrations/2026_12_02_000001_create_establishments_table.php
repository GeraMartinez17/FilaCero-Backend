<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('establishments', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('owner_user_id')->index('idx_establishments_owner');
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->string('address', 255);
            $table->string('phone', 20)->nullable();
            $table->string('timezone', 40)->default('America/Mexico_City');
            $table->boolean('accepting_tickets')->default(true);
            $table->boolean('is_active')->default(true)->index('idx_establishments_active');
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('establishments');
    }
};
