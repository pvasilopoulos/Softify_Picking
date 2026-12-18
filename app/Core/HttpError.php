<?php
declare(strict_types=1);

namespace App\Core;

final class HttpError extends \RuntimeException
{
    public function __construct(public readonly int $status, string $message = '')
    {
        parent::__construct($message ?: match ($status) {
            403 => 'Δεν έχετε πρόσβαση.',
            404 => 'Η σελίδα δεν βρέθηκε.',
            419 => 'Η σελίδα έληξε. Ανανεώστε και δοκιμάστε ξανά.',
            default => 'Σφάλμα.',
        });
    }
}
