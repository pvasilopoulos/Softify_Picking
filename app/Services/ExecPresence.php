<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\Auth;
use App\Core\Db;

/**
 * Εκτέλεση με πολλούς pickers: ποιος έχει ανοιχτή ποια παραγγελία και κοινή πρόοδος ελέγχου με scan.
 * Κάθε οθόνη στέλνει «παλμό» κάθε λίγα δευτερόλεπτα· μία γραμμή ανά χρήστη (η παραγγελία που βλέπει τώρα).
 */
final class ExecPresence
{
    /** Μετά από τόσα δευτερόλεπτα χωρίς παλμό ο χρήστης θεωρείται ότι έφυγε. */
    public const TTL = 25;

    /**
     * Καταγράφει τι βλέπει ο χρήστης και επιστρέφει την κατάσταση του batch για τους άλλους.
     * @return array{viewers:list<array{findoc:int, user:string}>, checks:array<string, float>}
     */
    public static function pulse(int $batchId, ?int $findoc): array
    {
        $db = App::db();
        $uid = (int) Auth::id();
        $db->tx(static function (Db $db) use ($uid, $batchId, $findoc) {
            $db->run('DELETE FROM exec_presence WHERE tenant_id = {T} AND (user_id = ? OR seen_at < ?)', [$uid, date('Y-m-d H:i:s', time() - 86400)]);
            $db->insert('exec_presence', ['user_id' => $uid, 'batch_id' => $batchId, 'findoc' => $findoc ?: null, 'seen_at' => now()]);
        });
        return self::state($batchId, $uid);
    }

    /**
     * Παλμός από την επεξεργασία παραγγελίας: καταγράφεται στο batch της (ώστε να φαίνεται και στην εκτέλεση)
     * και επιστρέφει ποιοι άλλοι την έχουν ανοιχτή. @return list<string>
     */
    public static function pulseOrder(int $findoc): array
    {
        $db = App::db();
        $uid = (int) Auth::id();
        $batch = (int) $db->value('SELECT batch_id FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
        $db->tx(static function (Db $db) use ($uid, $batch, $findoc) {
            $db->run('DELETE FROM exec_presence WHERE tenant_id = {T} AND user_id = ?', [$uid]);
            $db->insert('exec_presence', ['user_id' => $uid, 'batch_id' => $batch, 'findoc' => $findoc, 'seen_at' => now()]);
        });
        return self::forOrder($findoc, $uid);
    }

    /** Ποιοι (εκτός από τον χρήστη) έχουν ανοιχτή την παραγγελία τώρα, στην εκτέλεση ή στην επεξεργασία. @return list<string> */
    public static function forOrder(int $findoc, int $exceptUser = 0): array
    {
        $out = [];
        foreach (App::db()->all('SELECT p.user_id, u.name, u.username FROM exec_presence p LEFT JOIN users u ON u.tenant_id = {T} AND u.id = p.user_id
                WHERE p.tenant_id = {T} AND p.findoc = ? AND p.user_id <> ? AND p.seen_at >= ? ORDER BY p.seen_at', [$findoc, $exceptUser, date('Y-m-d H:i:s', time() - self::TTL)]) as $r) {
            $out[] = (string) ($r['name'] ?: $r['username'] ?: ('#' . $r['user_id']));
        }
        return array_values(array_unique($out));
    }

    /** Ο χρήστης έκλεισε την οθόνη. */
    public static function leave(): void
    {
        App::db()->run('DELETE FROM exec_presence WHERE tenant_id = {T} AND user_id = ?', [(int) Auth::id()]);
    }

    public static function state(int $batchId, int $exceptUser = 0): array
    {
        $db = App::db();
        $viewers = [];
        foreach ($db->all('SELECT p.findoc, p.user_id, u.name, u.username FROM exec_presence p LEFT JOIN users u ON u.tenant_id = {T} AND u.id = p.user_id
                WHERE p.tenant_id = {T} AND p.batch_id = ? AND p.user_id <> ? AND p.findoc IS NOT NULL AND p.seen_at >= ? ORDER BY p.seen_at', [$batchId, $exceptUser, date('Y-m-d H:i:s', time() - self::TTL)]) as $r) {
            $viewers[] = ['findoc' => (int) $r['findoc'], 'user' => (string) ($r['name'] ?: $r['username'] ?: ('#' . $r['user_id']))];
        }
        $checks = [];
        foreach ($db->all('SELECT l.id, l.qty_checked FROM order_lines l JOIN orders o ON o.tenant_id = {T} AND o.findoc = l.findoc
                WHERE l.tenant_id = {T} AND o.batch_id = ?', [$batchId]) as $r) {
            $checks[(string) $r['id']] = (float) $r['qty_checked'];
        }
        return ['viewers' => $viewers, 'checks' => $checks];
    }
}
