<?php
declare(strict_types=1);

namespace App\Soft1;

final class Soft1Exception extends \RuntimeException
{
    /** $uncertain: το αίτημα μπορεί να εκτελέστηκε στο SoftOne (π.χ. timeout) — ΔΕΝ ξαναστέλνεται αυτόματα. */
    public function __construct(string $message, public readonly bool $uncertain = false)
    {
        parent::__construct($message);
    }
}
