<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('tickets', function (Blueprint $t) {
            $t->id();
            $t->ulid('public_id')->unique();
            $t->foreignId('service_day_id')->constrained();
            $t->foreignId('patient_id')->constrained();
            $t->foreignId('booked_by_user_id')->nullable()->constrained('users');
            $t->foreignId('created_by_user_id')->nullable()->constrained('users');
            $t->enum('channel', ['online', 'counter']);
            $t->unsignedInteger('queue_number');
            $t->string('label', 12);
            $t->unsignedInteger('queue_order');
            $t->enum('status', ['waiting', 'called', 'completed', 'skipped', 'cancelled'])->default('waiting');
            $t->enum('status_detail', ['expired', 'service_day_closed'])->nullable();
            $t->enum('priority', ['elderly', 'pregnant', 'disabled', 'emergency'])->nullable();
            $t->unsignedTinyInteger('priority_rank')->storedAs('IF(priority IS NULL, 1, 0)');
            $t->unsignedSmallInteger('cycle')->default(0);
            $t->unsignedTinyInteger('skip_count')->default(0);
            $t->unsignedSmallInteger('recall_count')->default(0);
            $t->unsignedInteger('version')->default(1);
            $t->dateTime('issued_at');
            $t->dateTime('checked_in_at')->nullable();
            $t->dateTime('first_called_at')->nullable();
            $t->dateTime('cycle_started_at')->nullable();
            $t->dateTime('last_called_at')->nullable();
            $t->dateTime('service_started_at')->nullable();
            $t->dateTime('completed_at')->nullable();
            $t->dateTime('cancelled_at')->nullable();
            $t->dateTime('ended_at')->nullable();
            $t->string('end_reason', 160)->nullable();
            $t->timestamps();

            $t->unique(['service_day_id', 'queue_number']);
            $t->unique(['id', 'service_day_id', 'patient_id'], 'tickets_identity');
            $t->index(['service_day_id', 'status', 'priority_rank', 'queue_order'], 'tickets_queue');
            $t->index(['booked_by_user_id', 'issued_at']);
        });
        DB::statement('ALTER TABLE tickets ADD CONSTRAINT tickets_skip CHECK (skip_count <= 2)');

        Schema::create('active_tickets', function (Blueprint $t) {
            $t->unsignedBigInteger('ticket_id')->primary();
            $t->unsignedBigInteger('service_day_id');
            $t->unsignedBigInteger('patient_id');
            $t->unique(['service_day_id', 'patient_id']);
            // FK gabungan memastikan hari dan pasien cocok dengan tiketnya.
            $t->foreign(['ticket_id', 'service_day_id', 'patient_id'], 'active_matches_ticket')
                ->references(['id', 'service_day_id', 'patient_id'])->on('tickets');
        });

        Schema::create('current_calls', function (Blueprint $t) {
            $t->foreignId('service_day_id')->primary()->constrained();
            $t->foreignId('ticket_id')->unique()->constrained();
            $t->dateTime('called_at');
        });

        Schema::create('ticket_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('ticket_id')->constrained();
            $t->string('type', 30);
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->string('from_status', 12)->nullable();
            $t->string('to_status', 12)->nullable();
            $t->string('reason', 160)->nullable();
            $t->dateTime('created_at');
            $t->index(['ticket_id', 'type']);
        });

        Schema::create('service_day_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('service_day_id')->constrained();
            $t->string('type', 30);
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->string('reason', 160)->nullable();
            $t->dateTime('created_at');
        });

        Schema::create('ticket_qr_tokens', function (Blueprint $t) {
            $t->foreignId('ticket_id')->primary()->constrained();
            $t->char('token', 40)->unique();
        });

        Schema::create('request_keys', function (Blueprint $t) {
            $t->id();
            $t->unsignedBigInteger('actor_user_id');
            $t->string('action', 80);
            $t->string('idempotency_key', 80);
            $t->char('payload_hash', 64);
            $t->json('result')->nullable();
            $t->dateTime('created_at')->index();
            $t->unique(['actor_user_id', 'action', 'idempotency_key'], 'request_keys_unique');
        });

        Schema::create('notifications', function (Blueprint $t) {
            $t->id();
            $t->foreignId('user_id')->constrained();
            $t->foreignId('ticket_id')->constrained();
            $t->enum('type', ['near', 'called', 'schedule_changed']);
            $t->unsignedInteger('cycle')->default(0);
            $t->string('message', 255);
            $t->dateTime('read_at')->nullable();
            $t->dateTime('created_at');
            $t->unique(['ticket_id', 'type', 'cycle']);
            $t->index(['user_id', 'id']);
        });
    }

    public function down(): void
    {
        foreach (['notifications', 'request_keys', 'ticket_qr_tokens', 'service_day_events', 'ticket_events', 'current_calls', 'active_tickets', 'tickets'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
