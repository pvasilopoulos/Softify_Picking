<?php
declare(strict_types=1);

namespace App\Carriers;

/** Σφάλμα μεταφορέα. uncertain = δεν ξέρουμε αν η αποστολή δημιουργήθηκε (timeout) — έλεγχος στο portal πριν από νέα προσπάθεια. */
final class CarrierException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $uncertain = false)
    {
        parent::__construct($message);
    }
}
