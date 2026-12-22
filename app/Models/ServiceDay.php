<?php

namespace App\Models;

use App\Domain\Support\Clock;
use App\Domain\Support\Format;
use Carbon\CarbonImmutable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;
use Illuminate\Database\Eloquent\Relations\HasMany;
use Illuminate\Database\Eloquent\Relations\HasOne;

class ServiceDay extends Model
{
    protected $guarded = [];

    protected $casts = ['paused_at' => 'immutable_datetime', 'ended_at' => 'immutable_datetime'];

    public function clinic(): BelongsTo
    {
        return $this->belongsTo(Clinic::class);
    }

    public function tickets(): HasMany
    {
        return $this->hasMany(Ticket::class);
    }

    public function currentCall(): HasOne
    {
        return $this->hasOne(CurrentCall::class);
    }

    public function isToday(): bool
    {
        return $this->visit_date === Clock::today();
    }

    public function opensAt(): ?CarbonImmutable
    {
        return $this->opens_at ? Clock::at($this->visit_date, $this->opens_at) : null;
    }

    public function closesAt(): ?CarbonImmutable
    {
        return $this->closes_at ? Clock::at($this->visit_date, $this->closes_at) : null;
    }

    /** Jam fisik pelayanan: termasuk waktu buka, tidak termasuk waktu tutup. */
    public function withinServiceHours(): bool
    {
        $now = Clock::now();

        return $this->opens_at !== null && $now >= $this->opensAt() && $now < $this->closesAt();
    }

    public function hoursLabel(): ?string
    {
        return $this->opens_at
            ? Format::hour($this->opens_at).' – '.Format::hour($this->closes_at).' '.config('puskesmas.timezone_label')
            : null;
    }

    public function remaining(): int
    {
        return max(0, $this->quota - $this->used_slots);
    }

    /**
     * Status pemesanan online dengan prioritas Libur → Tutup → Penuh → Buka.
     *
     * @return array{0: 'holiday'|'closed'|'full'|'open', 1: ?string}
     */
    public function bookingStatus(): array
    {
        $now = Clock::now();
        if ($this->closure_scope === 'global') {
            return ['holiday', 'Libur Puskesmas: '.$this->closure_reason];
        }
        if ($this->clinic->archived_at || $this->opens_at === null) {
            return ['closed', 'Tidak ada pelayanan pada tanggal ini.'];
        }
        if ($this->closure_scope === 'clinic') {
            return ['closed', 'Poli ditutup: '.$this->closure_reason];
        }
        if ($this->visit_date < Clock::today() || $this->ended_at || $now >= $this->closesAt()) {
            return ['closed', 'Pelayanan pada tanggal ini sudah berakhir.'];
        }
        if ($this->visit_date > Clock::tomorrow()) {
            return ['closed', 'Pemesanan untuk tanggal ini belum dibuka.'];
        }
        if ($this->paused_at) {
            return ['closed', 'Layanan sedang dijeda sementara.'];
        }
        if ($now > $this->closesAt()->subMinutes(config('puskesmas.online_cutoff_minutes'))) {
            return ['closed', 'Pendaftaran online ditutup. Pelayanan sampai '.Format::hour($this->closes_at).'.'];
        }

        return $this->remaining() === 0 ? ['full', 'Kuota pada tanggal ini sudah habis.'] : ['open', null];
    }
}
