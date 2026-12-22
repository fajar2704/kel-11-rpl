<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class CurrentCall extends Model
{
    public $timestamps = false;

    public $incrementing = false;

    protected $primaryKey = 'service_day_id';

    protected $guarded = [];

    protected $casts = ['called_at' => 'immutable_datetime'];

    public function ticket(): BelongsTo
    {
        return $this->belongsTo(Ticket::class);
    }
}
