<?php

namespace App\Models;

use App\Domain\Support\Format;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasOne;

class Patient extends Model
{
    protected $guarded = [];

    protected $casts = ['birth_date' => 'date:Y-m-d'];

    public function user(): HasOne
    {
        return $this->hasOne(User::class);
    }

    /** Pencocokan identitas D-04: nama dan tanggal lahir harus sesuai dengan NIK yang tercatat. */
    public function matches(string $name, string $birthDate): bool
    {
        return mb_strtolower(Format::name($this->full_name)) === mb_strtolower(Format::name($name))
            && $this->birth_date->toDateString() === $birthDate;
    }
}
