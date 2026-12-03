<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    private const STATUSES = "'waiting','called','in_service','completed','cancelled','no_show','expired'";

    public function up(): void
    {
        $driver = DB::getDriverName();

        Schema::create('tickets', function (Blueprint $table) use ($driver) {
            $table->id();
            $table->foreignId('establishment_id')->constrained()->restrictOnDelete();
            $table->foreignId('service_id')->constrained()->restrictOnDelete();
            $table->unsignedBigInteger('client_user_id');
            $table->string('client_name', 120);
            $table->string('client_email', 190);
            $table->date('queue_date');
            $table->unsignedInteger('number');
            $table->string('status', 12);
            $table->string('cancel_reason', 255)->nullable();
            $table->unsignedBigInteger('attended_by_user_id')->nullable();
            $table->string('attended_by_name', 120)->nullable();
            $table->dateTime('created_at');
            $table->dateTime('called_at')->nullable();
            $table->dateTime('started_at')->nullable();
            $table->dateTime('finished_at')->nullable();
            $table->dateTime('cancelled_at')->nullable();
            $table->timestamp('updated_at')->nullable();

            if ($driver === 'sqlite') {
                $table->unsignedBigInteger('active_client_key')->nullable()
                    ->storedAs("CASE WHEN status IN ('waiting','called','in_service') THEN client_user_id END");
                $table->unsignedBigInteger('active_staff_key')->nullable()
                    ->storedAs("CASE WHEN status IN ('called','in_service') THEN attended_by_user_id END");
            }
        });

        if ($driver === 'mysql') {
            $this->addMySqlConstraints();
        } elseif ($driver === 'sqlite') {
            $this->addSqliteConstraints();
        } else {
            throw new RuntimeException('Turnos migrations support only MySQL and SQLite.');
        }
    }

    public function down(): void
    {
        Schema::dropIfExists('tickets');
    }

    private function addMySqlConstraints(): void
    {
        DB::statement(<<<'SQL'
ALTER TABLE tickets
  ADD COLUMN active_client_key BIGINT UNSIGNED
    GENERATED ALWAYS AS (CASE WHEN status IN ('waiting','called','in_service') THEN client_user_id END) STORED,
  ADD COLUMN active_staff_key BIGINT UNSIGNED
    GENERATED ALWAYS AS (CASE WHEN status IN ('called','in_service') THEN attended_by_user_id END) STORED,
  ADD CONSTRAINT chk_ticket_status CHECK (status IN
    ('waiting','called','in_service','completed','cancelled','no_show','expired')),
  ADD UNIQUE KEY uq_ticket_number (establishment_id, queue_date, number),
  ADD UNIQUE KEY uq_active_client (establishment_id, active_client_key),
  ADD UNIQUE KEY uq_active_staff (active_staff_key),
  ADD KEY idx_queue (establishment_id, queue_date, status, number),
  ADD KEY idx_client_history (client_user_id, created_at),
  ADD KEY idx_establishment_history (establishment_id, created_at)
SQL);
    }

    private function addSqliteConstraints(): void
    {
        DB::statement('CREATE TRIGGER chk_ticket_status_insert BEFORE INSERT ON tickets WHEN NEW.status NOT IN ('.self::STATUSES.") BEGIN SELECT RAISE(ABORT, 'Invalid tickets.status'); END");
        DB::statement('CREATE TRIGGER chk_ticket_status_update BEFORE UPDATE OF status ON tickets WHEN NEW.status NOT IN ('.self::STATUSES.") BEGIN SELECT RAISE(ABORT, 'Invalid tickets.status'); END");
        DB::statement('CREATE UNIQUE INDEX uq_ticket_number ON tickets (establishment_id, queue_date, number)');
        DB::statement('CREATE UNIQUE INDEX uq_active_client ON tickets (establishment_id, active_client_key)');
        DB::statement('CREATE UNIQUE INDEX uq_active_staff ON tickets (active_staff_key)');
        DB::statement('CREATE INDEX idx_queue ON tickets (establishment_id, queue_date, status, number)');
        DB::statement('CREATE INDEX idx_client_history ON tickets (client_user_id, created_at)');
        DB::statement('CREATE INDEX idx_establishment_history ON tickets (establishment_id, created_at)');
    }
};
