<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('ticket_counters', function (Blueprint $table) {
            $table->foreignId('establishment_id')->constrained()->cascadeOnDelete();
            $table->date('queue_date');
            $table->unsignedInteger('last_number');
            $table->primary(['establishment_id', 'queue_date'], 'pk_ticket_counters');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('ticket_counters');
    }
};
