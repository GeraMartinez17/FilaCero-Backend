<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('establishment_staff', function (Blueprint $table) {
            $table->id();
            $table->foreignId('establishment_id')->constrained()->cascadeOnDelete();
            $table->unsignedBigInteger('user_id');
            $table->string('employee_name', 120);
            $table->unsignedBigInteger('assigned_by_user_id');
            $table->timestamp('created_at')->nullable();
            $table->unique(['establishment_id', 'user_id'], 'uq_establishment_staff');
            $table->index('user_id', 'idx_establishment_staff_user');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('establishment_staff');
    }
};
