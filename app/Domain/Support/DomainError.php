<?php

namespace App\Domain\Support;

use RuntimeException;

/** Penolakan bisnis dengan kode stabil. Bukan kegagalan infrastruktur, sehingga tidak dicatat sebagai error. */
final class DomainError extends RuntimeException
{
    public function __construct(
        public readonly string $errorCode,
        string $message,
        public readonly int $status = 409,
        public readonly array $extra = [],
    ) {
        parent::__construct($message);
    }

    public static function stale(): self
    {
        return new self('STALE_STATE', 'Antrian sudah berubah. Perbarui daftar sebelum melanjutkan.');
    }

    public static function transition(string $message): self
    {
        return new self('INVALID_TRANSITION', $message);
    }

    public static function closed(string $message): self
    {
        return new self('BOOKING_CLOSED', $message);
    }
}
