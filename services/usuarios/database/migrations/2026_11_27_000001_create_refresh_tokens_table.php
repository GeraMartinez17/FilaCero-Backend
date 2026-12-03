<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('refresh_tokens', function (Blueprint $table) {
            $table->id();
            $table->foreignId('user_id')->constrained('users')->cascadeOnDelete();
            $table->char('family_id', 36)->index('idx_refresh_tokens_family_id');
            $table->string('client_type', 6);
            $table->char('token_hash', 64)->unique('uq_refresh_tokens_token_hash');
            $table->string('user_agent', 255)->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('rotated_at')->nullable();
            $table->dateTime('revoked_at')->nullable();
            $table->unsignedBigInteger('replaced_by_id')->nullable();
            $table->timestamp('created_at')->nullable();

            $table->index(['user_id', 'revoked_at'], 'idx_refresh_tokens_user_revoked');
        });

        if (DB::getDriverName() === 'mysql') {
            DB::statement("ALTER TABLE refresh_tokens ADD CONSTRAINT chk_refresh_tokens_client_type CHECK (client_type IN ('web', 'mobile'))");
        } elseif (DB::getDriverName() === 'sqlite') {
            DB::statement("CREATE TRIGGER chk_refresh_client_type_insert BEFORE INSERT ON refresh_tokens WHEN NEW.client_type NOT IN ('web', 'mobile') BEGIN SELECT RAISE(ABORT, 'Invalid refresh_tokens.client_type'); END");
            DB::statement("CREATE TRIGGER chk_refresh_client_type_update BEFORE UPDATE OF client_type ON refresh_tokens WHEN NEW.client_type NOT IN ('web', 'mobile') BEGIN SELECT RAISE(ABORT, 'Invalid refresh_tokens.client_type'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('refresh_tokens');
    }
};
