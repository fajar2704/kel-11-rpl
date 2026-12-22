<?php

namespace App\Models;

use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class Ticket extends Model
{
    public const PRIORITIES = [
        'elderly' => 'Lansia',
        'pregnant' => 'Ibu hamil',
        'disabled' => 'Penyandang disabilitas',
        'emergency' => 'Gawat darurat',
    ];

    protected $guarded = [];

    protected $casts = [
        'issued_at' => 'immutable_datetime', 'checked_in_at' => 'immutable_datetime',
        'first_called_at' => 'immutable_datetime', 'cycle_started_at' => 'immutable_datetime',
        'last_called_at' => 'immutable_datetime', 'service_started_at' => 'immutable_datetime',
        'completed_at' => 'immutable_datetime', 'cancelled_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime',
    ];

    public function serviceDay(): BelongsTo
    {
        return $this->belongsTo(ServiceDay::class);
    }

    public function patient(): BelongsTo
    {
        return $this->belongsTo(Patient::class);
    }

    public function skippableAt(): ?CarbonImmutable
    {
        return $this->cycle_started_at?->addMinutes(config('puskesmas.skip_after_minutes'));
    }

    public function canBeCancelled(): bool
    {
        return $this->status === 'waiting' && $this->status_detail === null && $this->first_called_at === null;
    }

    public function canReturn(): bool
    {
        return $this->status === 'skipped' && $this->status_detail === null;
    }
}
