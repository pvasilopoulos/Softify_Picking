<?php
declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\App;
use App\Core\Auth;

/**
 * Ιστορικό AI (ai_runs): αναζήτηση, λεπτομέρειες, χρήση. Χωρίς ai.audit ο χρήστης βλέπει μόνο τις δικές του ενέργειες.
 * Οι εγγραφές δεν αλλάζουν ούτε σβήνονται από την εφαρμογή — μόνο η αυτόματη διαγραφή μετά τις ημέρες διατήρησης.
 */
final class AiAudit
{
    /** @return array{user:int, feature:string, status:string, from:string, to:string, q:string, fb:string} */
    public static function filters(array $in, bool $all): array
    {
        $d = static fn($v) => preg_match('/^\d{4}-\d{2}-\d{2}$/', (string) $v) ? (string) $v : '';
        return [
            'user' => $all ? max(-1, (int) ($in['user'] ?? 0)) : (int) Auth::id(), // -1 = Σύστημα (αυτόματα)
            'feature' => array_key_exists((string) ($in['feature'] ?? ''), Ai::FEATURES) ? (string) $in['feature'] : '',
            'status' => array_key_exists((string) ($in['status'] ?? ''), Ai::STATUS) ? (string) $in['status'] : '',
            'from' => $d($in['from'] ?? '') ?: date('Y-m-d', strtotime('-30 days')),
            'to' => $d($in['to'] ?? ''),
            'q' => mb_substr(trim((string) ($in['q'] ?? '')), 0, 100),
            'fb' => in_array((string) ($in['fb'] ?? ''), ['up', 'down', 'none'], true) ? (string) $in['fb'] : '',
        ];
    }

    /** @return array{0:string, 1:list<mixed>} */
    private static function where(array $f): array
    {
        $w = ['r.tenant_id = {T}', 'r.created_at >= ?'];
        $p = [$f['from'] . ' 00:00:00'];
        if ($f['to'] !== '') {
            $w[] = 'r.created_at <= ?';
            $p[] = $f['to'] . ' 23:59:59';
        }
        if ($f['user'] > 0) {
            $w[] = 'r.user_id = ?';
            $p[] = $f['user'];
        } elseif ($f['user'] === -1) {
            $w[] = 'r.user_id IS NULL';
        }
        if ($f['feature'] !== '') {
            $w[] = 'r.feature = ?';
            $p[] = $f['feature'];
        }
        if ($f['status'] !== '') {
            $w[] = 'r.status = ?';
            $p[] = $f['status'];
        }
        if ($f['q'] !== '') {
            $w[] = '(r.question LIKE ? OR r.answer LIKE ? OR r.ref LIKE ? OR r.error LIKE ?)';
            array_push($p, "%{$f['q']}%", "%{$f['q']}%", "%{$f['q']}%", "%{$f['q']}%");
        }
        if ($f['fb'] !== '') {
            $w[] = match ($f['fb']) { 'up' => 'r.feedback = 1', 'down' => 'r.feedback = -1', default => 'r.feedback IS NULL' };
        }
        return [implode(' AND ', $w), $p];
    }

    public static function search(array $f, int $limit = 100, int $offset = 0, bool $content = false): array
    {
        [$w, $p] = self::where($f);
        $cols = 'r.id, r.user_id, r.feature, r.ref, r.status, r.calls, r.tokens_in, r.tokens_out, r.cost, r.ms, r.model, r.error, r.feedback, r.feedback_note, r.accepted, r.created_at, u.name AS user_name'
            . ($content ? ', r.question, r.answer, r.tools' : ', SUBSTR(r.question, 1, 160) AS question');
        return App::db()->all("SELECT $cols FROM ai_runs r LEFT JOIN users u ON u.tenant_id = {T} AND u.id = r.user_id WHERE $w ORDER BY r.id DESC LIMIT " . max(1, $limit) . ' OFFSET ' . max(0, $offset), $p);
    }

    public static function count(array $f): int
    {
        [$w, $p] = self::where($f);
        return (int) App::db()->value("SELECT COUNT(*) FROM ai_runs r WHERE $w", $p);
    }

    /** Μία ενέργεια με τις κλήσεις της (μόνο δική σας χωρίς ai.audit). */
    public static function get(int $id, bool $all): ?array
    {
        $db = App::db();
        $r = $db->one('SELECT r.*, u.name AS user_name FROM ai_runs r LEFT JOIN users u ON u.tenant_id = {T} AND u.id = r.user_id WHERE r.tenant_id = {T} AND r.id = ?', [$id]);
        if ($r === null || (!$all && (int) $r['user_id'] !== (int) Auth::id())) {
            return null;
        }
        $r['tools'] = $r['tools'] ? (json_decode((string) $r['tools'], true) ?: []) : [];
        $r['accepted'] = $r['accepted'] ? (json_decode((string) $r['accepted'], true) ?: []) : [];
        $r['label'] = Ai::FEATURES[$r['feature']][0] ?? $r['feature'];
        $r['calls_log'] = $db->all('SELECT model, tokens_in, tokens_out, cost, ms, ok, error, created_at FROM ai_log WHERE tenant_id = {T} AND run_id = ? ORDER BY id', [$id]);
        return $r;
    }

    /** Χρήση των τελευταίων Ν ημερών: σύνολα, ανά ημέρα, χρήστη, λειτουργία, συχνές ερωτήσεις. */
    public static function usage(int $days): array
    {
        $db = App::db();
        $from = date('Y-m-d 00:00:00', strtotime('-' . ($days - 1) . ' days'));
        $agg = "COUNT(*) AS runs, COALESCE(SUM(cost), 0) AS cost, COALESCE(SUM(tokens_in + tokens_out), 0) AS tokens,
            SUM(CASE WHEN status = 'ok' THEN 1 ELSE 0 END) AS ok, SUM(CASE WHEN status = 'error' THEN 1 ELSE 0 END) AS errors,
            SUM(CASE WHEN status = 'refusal' THEN 1 ELSE 0 END) AS refusals, SUM(CASE WHEN status = 'blocked' THEN 1 ELSE 0 END) AS blocked,
            SUM(CASE WHEN feedback = 1 THEN 1 ELSE 0 END) AS up, SUM(CASE WHEN feedback = -1 THEN 1 ELSE 0 END) AS down,
            SUM(CASE WHEN accepted IS NOT NULL THEN 1 ELSE 0 END) AS accepted";
        $num = static function (array $r): array {
            foreach (['runs', 'ok', 'errors', 'refusals', 'blocked', 'up', 'down', 'accepted', 'tokens'] as $k) {
                $r[$k] = (int) ($r[$k] ?? 0);
            }
            $r['cost'] = (float) ($r['cost'] ?? 0);
            $r['acc_rate'] = $r['ok'] > 0 ? (int) round(100 * $r['accepted'] / $r['ok']) : null;
            return $r;
        };
        $tot = $num($db->one("SELECT $agg FROM ai_runs WHERE tenant_id = {T} AND created_at >= ?", [$from]) ?? []);
        $byDay = [];
        foreach ($db->all('SELECT created_at, cost, status FROM ai_runs WHERE tenant_id = {T} AND created_at >= ?', [$from]) as $r) {
            $d = substr((string) $r['created_at'], 0, 10);
            $byDay[$d] ??= ['runs' => 0, 'cost' => 0.0, 'bad' => 0];
            $byDay[$d]['runs']++;
            $byDay[$d]['cost'] += (float) $r['cost'];
            $byDay[$d]['bad'] += in_array($r['status'], ['error', 'refusal'], true) ? 1 : 0;
        }
        $days_ = [];
        for ($i = $days - 1; $i >= 0; $i--) {
            $d = date('Y-m-d', strtotime("-$i days"));
            $days_[$d] = $byDay[$d] ?? ['runs' => 0, 'cost' => 0.0, 'bad' => 0];
        }
        $users = array_map($num, $db->all("SELECT r.user_id, u.name, $agg FROM ai_runs r LEFT JOIN users u ON u.tenant_id = {T} AND u.id = r.user_id
            WHERE r.tenant_id = {T} AND r.created_at >= ? GROUP BY r.user_id, u.name ORDER BY cost DESC", [$from]));
        foreach ($users as &$u) {
            $u['limits'] = $u['user_id'] ? Ai::limits((int) $u['user_id']) : null;
            $u['month'] = $u['user_id'] ? Ai::userUsage((int) $u['user_id'])['spent'] : 0.0;
        }
        unset($u);
        $features = array_map($num, $db->all("SELECT feature, $agg FROM ai_runs WHERE tenant_id = {T} AND created_at >= ? GROUP BY feature ORDER BY cost DESC", [$from]));
        // Συχνές ερωτήσεις στον βοηθό (ίδιο κείμενο, πεζά)
        $qs = [];
        foreach ($db->all("SELECT question FROM ai_runs WHERE tenant_id = {T} AND feature = 'assistant' AND ref IS NULL AND question IS NOT NULL AND created_at >= ?", [$from]) as $r) {
            $k = mb_strtolower(trim(preg_replace('/\s+/u', ' ', (string) $r['question'])));
            $k = rtrim($k, " ;?.;!");
            if ($k !== '' && mb_strlen($k) <= 300) {
                $qs[$k] = ($qs[$k] ?? 0) + 1;
            }
        }
        arsort($qs);
        return ['days' => $days, 'total' => $tot, 'by_day' => $days_, 'users' => $users, 'features' => $features, 'top' => array_slice($qs, 0, 15, true),
            'month' => Ai::spent(), 'budget' => Ai::config()['budget']];
    }
}
