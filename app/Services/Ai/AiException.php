<?php
declare(strict_types=1);

namespace App\Services\Ai;

/** Σφάλμα AI με μήνυμα κατάλληλο για τον χρήστη· status για το ιστορικό: blocked (όριο / ρύθμιση / δικαίωμα), refusal, error. */
final class AiException extends \RuntimeException
{
    public function __construct(string $message, public readonly string $status = 'error')
    {
        parent::__construct($message);
    }
}