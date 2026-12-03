<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const STATUSES = "'pending','sent','failed','expired'";

    public function up(): void
    {
        $driver = DB::getDriverName();

        if (! in_array($driver, ['mysql', 'sqlite'], true)) {
            throw new RuntimeException('Notificaciones migrations support only MySQL and SQLite.');
        }

        Schema::create('notifications', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('ticket_id');
            $table->unsignedBigInteger('user_id');
            $table->string('type', 30);
            $table->string('recipient_email', 190);
            $table->string('recipient_name', 120);
            $table->string('subject', 190);
            $table->json('payload');
            $table->string('status', 10);
            $table->unsignedTinyInteger('attempts')->default(0);
            $table->dateTime('last_attempt_at')->nullable();
            $table->string('provider_message_id', 100)->nullable();
            $table->string('error_code', 50)->nullable();
            $table->string('error_message', 500)->nullable();
            $table->dateTime('expires_at');
            $table->dateTime('sent_at')->nullable();
            $table->timestamps();

            $table->unique(['ticket_id', 'type'], 'uq_notifications_ticket_type');
            $table->index(['user_id', 'created_at'], 'idx_notifications_user_created');
            $table->index(['status', 'created_at'], 'idx_notifications_status_created');
        });

        if ($driver === 'mysql') {
            DB::statement('ALTER TABLE notifications ADD CONSTRAINT chk_notifications_status CHECK (status IN ('.self::STATUSES.'))');
        } else {
            DB::statement('CREATE TRIGGER chk_notifications_status_insert BEFORE INSERT ON notifications WHEN NEW.status NOT IN ('.self::STATUSES.") BEGIN SELECT RAISE(ABORT, 'Invalid notifications.status'); END");
            DB::statement('CREATE TRIGGER chk_notifications_status_update BEFORE UPDATE OF status ON notifications WHEN NEW.status NOT IN ('.self::STATUSES.") BEGIN SELECT RAISE(ABORT, 'Invalid notifications.status'); END");
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('notifications');
    }
};
