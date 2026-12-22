<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Clinic extends Model
{
    protected $guarded = [];

    protected $casts = ['archived_at' => 'immutable_datetime'];

    public function schedules(): HasMany
    {
        return $this->hasMany(ClinicSchedule::class)->orderBy('weekday');
    }

    public function scopeActive(Builder $q): Builder
    {
        return $q->whereNull('archived_at')->orderBy('sort_order')->orderBy('id');
    }
}
