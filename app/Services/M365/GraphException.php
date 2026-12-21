<?php
declare(strict_types=1);

namespace App\Services\M365;

/** Σφάλμα Microsoft 365 / Graph με μήνυμα στα ελληνικά. Ο κωδικός είναι το HTTP status (0 = πριν την κλήση). */
final class GraphException extends \RuntimeException
{
}
