<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('clinics', function (Blueprint $t) {
            $t->id();
            $t->string('prefix', 3)->unique();
            $t->string('name', 80);
            $t->string('description', 255)->nullable();
            $t->unsignedSmallInteger('avg_minutes');
            $t->unsignedSmallInteger('sort_order')->default(0);
            $t->dateTime('archived_at')->nullable();
            $t->timestamps();
        });

        Schema::create('clinic_schedules', function (Blueprint $t) {
            $t->id();
            $t->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $t->unsignedTinyInteger('weekday'); // ISO, 1 = Senin
            $t->time('opens_at');
            $t->time('closes_at');
            $t->unsignedSmallInteger('quota');
            $t->unique(['clinic_id', 'weekday']);
        });
        DB::statement('ALTER TABLE clinic_schedules ADD CONSTRAINT schedules_valid CHECK (weekday BETWEEN 1 AND 7 AND opens_at < closes_at)');

        Schema::create('staff_clinic_assignments', function (Blueprint $t) {
            $t->foreignId('user_id')->constrained()->cascadeOnDelete();
            $t->foreignId('clinic_id')->constrained()->cascadeOnDelete();
            $t->primary(['user_id', 'clinic_id']);
        });

        Schema::create('service_closures', function (Blueprint $t) {
            $t->id();
            $t->date('closure_date')->index();
            $t->foreignId('clinic_id')->nullable()->constrained()->cascadeOnDelete(); // null = seluruh Puskesmas
            $t->string('reason', 160);
            $t->foreignId('created_by_user_id')->nullable()->constrained('users');
            $t->timestamps();
        });

        // Kunci konfigurasi kalender: satu baris yang dikunci saat publikasi dan perubahan aturan.
        Schema::create('calendar_lock', function (Blueprint $t) {
            $t->unsignedTinyInteger('id')->primary();
        });
        DB::table('calendar_lock')->insert(['id' => 1]);

        Schema::create('service_days', function (Blueprint $t) {
            $t->id();
            $t->foreignId('clinic_id')->constrained();
            $t->date('visit_date');
            $t->time('opens_at')->nullable(); // null = tidak ada jadwal
            $t->time('closes_at')->nullable();
            $t->string('prefix', 3);
            $t->unsignedSmallInteger('avg_minutes');
            $t->unsignedSmallInteger('quota')->default(0);
            $t->unsignedSmallInteger('used_slots')->default(0);
            $t->unsignedInteger('last_number')->default(0);
            $t->unsignedInteger('last_queue_order')->default(0);
            $t->enum('closure_scope', ['global', 'clinic'])->nullable();
            $t->string('closure_reason', 160)->nullable();
            $t->dateTime('paused_at')->nullable();
            $t->string('pause_reason', 160)->nullable();
            $t->dateTime('ended_at')->nullable(); // hari ditutup oleh petugas atau penjadwal
            $t->string('end_reason', 160)->nullable();
            $t->unsignedInteger('revision')->default(1);
            $t->timestamps();
            $t->unique(['clinic_id', 'visit_date']);
            $t->index('visit_date');
        });
        DB::statement('ALTER TABLE service_days ADD CONSTRAINT days_slots CHECK (used_slots <= quota)');
    }

    public function down(): void
    {
        foreach (['service_days', 'calendar_lock', 'service_closures', 'staff_clinic_assignments', 'clinic_schedules', 'clinics'] as $table) {
            Schema::dropIfExists($table);
        }
    }
};
