<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\BelongsToMany;
use Illuminate\Foundation\Auth\User as Authenticatable;

class User extends Authenticatable
{
    protected $guarded = [];

    protected $hidden = ['password_hash'];

    protected $authPasswordName = 'password_hash';

    protected $casts = [
        'must_change_password' => 'boolean',
        'temporary_password_expires_at' => 'immutable_datetime',
        'first_failed_at' => 'immutable_datetime',
        'locked_until' => 'immutable_datetime',
    ];

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function clinics(): BelongsToMany
    {
        return $this->belongsToMany(Clinic::class, 'staff_clinic_assignments');
    }

    public function worksAt(int $clinicId): bool
    {
        return $this->role === 'staff' && $this->clinics()->whereKey($clinicId)->exists();
    }

    public function homePath(): string
    {
        return match ($this->role) {
            'staff' => '/petugas',
            'admin' => '/admin',
            default => '/tiket',
        };
    }

    public function getRememberTokenName(): string
    {
        return ''; // Fitur "ingat saya" tidak tersedia karena sesi berakhir setelah 30 menit.
    }
}
