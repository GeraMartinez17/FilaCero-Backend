<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Run the migrations.
     */
    public function up(): void
    {
        Schema::create('users', function (Blueprint $table) {
            $table->id();
            $table->string('name', 120);
            $table->string('email', 190)->unique('uq_users_email');
            $table->string('password', 255);
            $table->string('role', 10)->index('idx_users_role');
            $table->string('phone', 20)->nullable();
            $table->boolean('is_active')->default(true);
            $table->foreignId('created_by_user_id')
                ->nullable()
                ->constrained('users')
                ->cascadeOnDelete();
            $table->index('created_by_user_id', 'idx_users_created_by_user_id');
            $table->dateTime('last_login_at')->nullable();
            $table->timestamps();
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE users ADD CONSTRAINT chk_users_role CHECK (role IN ('admin', 'employee', 'client'))");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER chk_users_role_insert BEFORE INSERT ON users WHEN NEW.role NOT IN ('admin', 'employee', 'client') BEGIN SELECT RAISE(ABORT, 'Invalid users.role'); END");
            DB::statement("CREATE TRIGGER chk_users_role_update BEFORE UPDATE OF role ON users WHEN NEW.role NOT IN ('admin', 'employee', 'client') BEGIN SELECT RAISE(ABORT, 'Invalid users.role'); END");
        }

    }

    /**
     * Reverse the migrations.
     */
    public function down(): void
    {
        Schema::dropIfExists('users');
    }
};
