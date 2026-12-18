<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Carriers\AcsCarrier;
use App\Carriers\Carriers;

/** Έλεγχος σύνδεσης μεταφορέων και λίστα παραλαβής ACS. */
final class CarriersController
{
    /** Δοκιμή με τα αποθηκευμένα στοιχεία (χωρίς δημιουργία αποστολής). */
    public function test(string $code): string
    {
        if (!in_array($code, Carriers::LIVE, true)) {
            return json_out(['ok' => false, 'message' => 'Δεν υπάρχει live σύνδεση για αυτόν τον μεταφορέα.']);
        }
        try {
            $msg = Carriers::live($code)->test();
            event('carrier_test', $code, ['ok' => true]);
            return json_out(['ok' => true, 'message' => $msg]);
        } catch (\Throwable $e) {
            event('carrier_test', $code, ['ok' => false, 'error' => $e->getMessage()]);
            return json_out(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    /** Γενική Ταχυδρομική: κλείσιμο των αποστολών της ημέρας (ClosePendingJobs). */
    public function genikiClose(): never
    {
        try {
            $g = Carriers::live('GENIKI');
            $msg = $g instanceof \App\Carriers\GenikiCarrier ? $g->closeDay() : '';
            event('geniki_close', date('Y-m-d'));
            flash('success', $msg);
        } catch (\Throwable $e) {
            flash('error', $e->getMessage());
        }
        redirect('/execute');
    }

    /** ACS: έκδοση λίστας παραλαβής της ημέρας και εκτύπωσή της (οριστικοποιεί τα voucher). */
    public function acsPickup(): string
    {
        $dir = \App\Core\Tenant::dir() . '/labels';
        try {
            $acs = Carriers::live('ACS');
            if (!$acs instanceof AcsCarrier) {
                throw new \RuntimeException('Η ACS δεν είναι σε λειτουργία live.');
            }
            [$no, $pdf] = $acs->pickupList();
            event('acs_pickup_list', $no, ['date' => date('Y-m-d')]);
            if ($pdf === null) {
                flash('success', "Εκδόθηκε η λίστα παραλαβής ACS {$no}, αλλά το PDF δεν επιστράφηκε.");
                redirect('/execute');
            }
            is_dir($dir) || mkdir($dir, 0775, true);
            file_put_contents($dir . '/acs_pickup_' . date('Y-m-d') . '_' . preg_replace('/\D/', '', $no) . '.pdf', $pdf);
            header('Content-Type: application/pdf');
            header('Content-Disposition: inline; filename="ACS-pickup-' . preg_replace('/\D/', '', $no) . '.pdf"');
            return $pdf;
        } catch (\Throwable $e) {
            flash('error', $e->getMessage());
            redirect('/execute');
        }
    }

    /** Επανεκτύπωση λίστας παραλαβής ACS που έχει ήδη εκδοθεί σήμερα. */
    public function acsPickupFile(string $no): string
    {
        $file = \App\Core\Tenant::dir() . '/labels/acs_pickup_' . date('Y-m-d') . '_' . preg_replace('/\D/', '', $no) . '.pdf';
        is_file($file) || abort(404);
        header('Content-Type: application/pdf');
        return (string) file_get_contents($file);
    }

    /** Λίστες παραλαβής ACS που εκδόθηκαν σήμερα (για την οθόνη Εκτέλεσης). */
    public static function todayPickupLists(): array
    {
        $out = [];
        foreach (glob(\App\Core\Tenant::dir() . '/labels/acs_pickup_' . date('Y-m-d') . '_*.pdf') ?: [] as $f) {
            $out[] = preg_replace('/^.*_(\d+)\.pdf$/', '$1', $f);
        }
        return $out;
    }
}
