<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Live;

/** /live: τι άλλαξε μετά την έκδοση v (για ζωντανή ενημέρωση σελίδων). Δεν μετρά ως δραστηριότητα του χρήστη. */
final class LiveController
{
    public function poll(): never
    {
        session_write_close();   // χωρίς κλείδωμα της συνεδρίας: τα υπόλοιπα αιτήματα της σελίδας δεν περιμένουν
        header('Cache-Control: no-store');
        $v = (int) input('v', 0);
        $out = $v > 0 ? Live::since($v) : ['v' => Live::version(), 'changes' => []];
        if (input('c') || !empty($out['changes']) || !empty($out['reset'])) {
            $out['counts'] = Live::counts();
        }
        json_out($out);
    }
}
