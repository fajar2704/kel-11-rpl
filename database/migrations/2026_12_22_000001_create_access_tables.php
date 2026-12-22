<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('patients', function (Blueprint $t) {
            $t->id();
            $t->char('nik', 16)->unique();
            $t->string('full_name', 120);
            $t->date('birth_date');
            $t->enum('sex', ['L', 'P'])->nullable();
            $t->string('phone', 20)->nullable();
            $t->string('address', 255)->nullable();
            $t->timestamps();
        });
        DB::statement("ALTER TABLE patients ADD CONSTRAINT patients_nik_format CHECK (nik REGEXP '^[0-9]{16}$')");

        Schema::create('users', function (Blueprint $t) {
            $t->id();
            $t->foreignId('patient_id')->nullable()->unique()->constrained();
            $t->string('name', 120);
            $t->string('login_phone', 20)->nullable()->unique();
            $t->string('password_hash');
            $t->enum('role', ['patient', 'staff', 'admin'])->index();
            $t->enum('status', ['active', 'disabled'])->default('active');
            $t->boolean('must_change_password')->default(false);
            $t->dateTime('temporary_password_expires_at')->nullable();
            $t->unsignedTinyInteger('failed_logins')->default(0);
            $t->dateTime('first_failed_at')->nullable();
            $t->dateTime('locked_until')->nullable();
            $t->timestamps();
        });

        // Satu baris per sesi login. Menghapus baris membatalkan sesi di server,
        // dan last_interaction_at tidak disentuh oleh polling.
        Schema::create('login_sessions', function (Blueprint $t) {
            $t->char('id', 40)->primary();
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->dateTime('last_interaction_at');
            $t->dateTime('created_at');
        });

        Schema::create('sessions', function (Blueprint $t) {
            $t->string('id')->primary();
            $t->unsignedBigInteger('user_id')->nullable()->index();
            $t->string('ip_address', 45)->nullable();
            $t->text('user_agent')->nullable();
            $t->longText('payload');
            $t->integer('last_activity')->index();
        });

        Schema::create('admin_audit_events', function (Blueprint $t) {
            $t->id();
            $t->foreignId('actor_user_id')->nullable()->constrained('users');
            $t->string('action', 60);
            $t->string('subject_type', 40)->nullable();
            $t->unsignedBigInteger('subject_id')->nullable();
            $t->json('details')->nullable();
            $t->dateTime('created_at');
            $t->index(['action', 'created_at']);
        });
    }

    public function down(): void
    {
        foreach (['admin_audit_events', 'sessions', 'login_sessions', 'users', 'patients'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
