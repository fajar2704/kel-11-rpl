<?php

namespace App\Domain\Access;

use App\Domain\Support\Clock;
use App\Models\User;
use Illuminate\Support\Facades\DB;

/** Audit admin memuat ID internal dan alasan operasional. Jangan masukkan NIK, telepon, atau kata sandi. */
final class Audit
{
    public static function record(?User $actor, string $action, ?string $type = null, ?int $id = null, array $details = []): void
    {
        DB::table('admin_audit_events')->insert([
            'actor_user_id' => $actor?->id,
            'action' => $action,
            'subject_type' => $type,
            'subject_id' => $id,
            'details' => $details ? json_encode($details) : null,
            'created_at' => Clock::now(),
        ]);
    }
}
