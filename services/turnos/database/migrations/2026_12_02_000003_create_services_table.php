<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('services', function (Blueprint $table) {
            $table->id();
            $table->foreignId('establishment_id')->constrained()->cascadeOnDelete();
            $table->string('name', 120);
            $table->string('description', 500)->nullable();
            $table->unsignedSmallInteger('avg_duration_min');
            $table->boolean('is_active')->default(true);
            $table->timestamps();
            $table->index(['establishment_id', 'is_active'], 'idx_services_establishment_active');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('services');
    }
};
