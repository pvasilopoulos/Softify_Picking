<?php
declare(strict_types=1);

namespace Modules\Returns;

/** Σφάλμα παρόχου πληρωμών· uncertain = το αίτημα μπορεί να έφτασε (timeout): δεν ξαναστέλνεται χωρίς έλεγχο. */
final class ProviderException extends \RuntimeException
{
    public function __construct(string $message, public readonly bool $uncertain = false)
    {
        parent::__construct($message);
    }
}
