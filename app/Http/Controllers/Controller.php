<?php

namespace App\Http\Controllers;

use App\Domain\Support\DomainError;
use App\Models\User;
use Illuminate\Http\Request;

abstract class Controller
{
    protected function user(): User
    {
        return auth()->user();
    }

    protected function key(Request $request): string
    {
        return (string) $request->header('Idempotency-Key', '');
    }

    /** Petugas hanya dapat mengakses poli sesuai penugasan (FR-5). */
    protected function authorizeClinic(int $clinicId): void
    {
        if (! $this->user()->worksAt($clinicId)) {
            throw new DomainError('FORBIDDEN', 'Anda tidak ditugaskan di poli ini.', 403);
        }
    }

    protected function identityRules(string $prefix = ''): array
    {
        return [
            $prefix.'nik' => ['required', 'regex:/^\d{16}$/'],
            $prefix.'full_name' => ['required', 'string', 'min:2', 'max:120'],
            $prefix.'birth_date' => ['required', 'date_format:Y-m-d', 'before_or_equal:today', 'after:1900-01-01'],
        ];
    }
}
