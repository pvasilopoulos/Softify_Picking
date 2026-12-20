<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Mailer;
use App\Services\Report;

/** Καθημερινή αναφορά: προεπισκόπηση PDF, αποστολή δοκιμής, δοκιμή SMTP. */
final class ReportController
{
    private function day(): string
    {
        $d = (string) input('date', '');
        return preg_match('/^\d{4}-\d{2}-\d{2}$/', $d) ? $d : Report::dayFor();
    }

    public function pdf(): never
    {
        try {
            $pdf = Report::pdf(Report::data($this->day()));
        } catch (\RuntimeException $e) {
            abort(500, $e->getMessage());
        }
        header('Content-Type: application/pdf');
        header('Content-Disposition: inline; filename="anafora-' . $this->day() . '.pdf"');
        echo $pdf;
        exit;
    }

    /** Αποστολή τώρα στους παραλήπτες των ρυθμίσεων (ή σε όσους γράφτηκαν στη φόρμα). */
    public function send(): never
    {
        $to = Mailer::parse((string) input('rep_to', '')) ?: Mailer::parse(Report::config()['to']);
        try {
            Report::send($this->day(), $to);
            json_out(['ok' => true, 'message' => 'Στάλθηκε σε ' . implode(', ', $to) . '.']);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'message' => $e->getMessage()]);
        }
    }

    public function mailTest(): never
    {
        $to = Mailer::parse((string) input('to', ''));
        try {
            Mailer::send($to, 'Δοκιμή email · ' . \App\Core\Brand::title(), '<p>Το email από το ' . e(\App\Core\Brand::title()) . ' λειτουργεί.</p>');
            \App\Core\Audit::log('mail.test', 'smtp', ['to' => $to], 'Δοκιμαστικό email → ' . implode(', ', $to), 'info', 'settings');
            json_out(['ok' => true, 'message' => 'Στάλθηκε σε ' . implode(', ', $to) . '.']);
        } catch (\Throwable $e) {
            json_out(['ok' => false, 'message' => $e->getMessage()]);
        }
    }
}
