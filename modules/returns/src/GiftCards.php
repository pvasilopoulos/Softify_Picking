<?php
declare(strict_types=1);

namespace Modules\Returns;

use App\Core\App;
use App\Core\Audit;
use App\Core\Auth;
use App\Core\Db;

/**
 * Gift cards: μητρώο κωδικών με υπόλοιπο και κινήσεις (έκδοση, επαναφόρτιση, χρέωση, διόρθωση, ακύρωση).
 * Κωδικός: ΠΡΟΘΕΜΑ-XXXX-XXXX-XXXX χωρίς χαρακτήρες που μπερδεύονται (0/O, 1/I/L).
 * Κάρτες του e-shop που δεν εκδόθηκαν εδώ καταχωρίζονται ως «εξωτερικές» για να επαναφορτιστούν.
 */
final class GiftCards
{
    private const ALPHABET = 'ABCDEFGHJKMNPQRSTUVWXYZ23456789';

    public const MOVES = ['issue' => 'Έκδοση', 'recharge' => 'Επαναφόρτιση', 'redeem' => 'Χρέωση', 'adjust' => 'Διόρθωση', 'cancel' => 'Μηδενισμός', 'register' => 'Καταχώριση'];

    public static function normalize(string $code): string
    {
        return strtoupper(preg_replace('/[^A-Za-z0-9\-]/', '', trim($code)));
    }

    public static function generate(): string
    {
        $p = Refunds::config()['giftcard']['prefix'];
        $max = strlen(self::ALPHABET) - 1;
        do {
            $parts = [];
            for ($g = 0; $g < 3; $g++) {
                $s = '';
                for ($i = 0; $i < 4; $i++) {
                    $s .= self::ALPHABET[random_int(0, $max)];
                }
                $parts[] = $s;
            }
            $code = ($p !== '' ? $p . '-' : '') . implode('-', $parts);
        } while (App::db()->value('SELECT 1 FROM rt_giftcards WHERE tenant_id = {T} AND code = ?', [$code]));
        return $code;
    }

    public static function find(string $code): ?array
    {
        $code = self::normalize($code);
        if ($code === '') {
            return null;
        }
        $c = App::db()->one('SELECT * FROM rt_giftcards WHERE tenant_id = {T} AND code = ?', [$code])
            ?? App::db()->one("SELECT * FROM rt_giftcards WHERE tenant_id = {T} AND REPLACE(code, '-', '') = ?", [str_replace('-', '', $code)]);
        return $c ? self::decorate($c) : null;
    }

    public static function get(int $id): ?array
    {
        $c = App::db()->one('SELECT * FROM rt_giftcards WHERE tenant_id = {T} AND id = ?', [$id]);
        return $c ? self::decorate($c) : null;
    }

    /** Κατάσταση εμφάνισης: active · blocked · expired · empty. */
    private static function decorate(array $c): array
    {
        $c['balance'] = (float) $c['balance'];
        $c['state'] = $c['status'] === 'blocked' ? 'blocked' : ($c['expires_at'] && $c['expires_at'] < date('Y-m-d') ? 'expired' : ($c['balance'] <= 0 ? 'empty' : 'active'));
        return $c;
    }

    /** Νέα gift card. $o: customer_name, email, phone, source, ref, note, months. */
    public static function issue(float $amount, array $o = []): array
    {
        if ($amount <= 0) {
            throw new \RuntimeException('Το ποσό πρέπει να είναι μεγαλύτερο από 0.');
        }
        $months = (int) ($o['months'] ?? Refunds::config()['giftcard']['months']);
        $code = self::generate();
        $id = App::db()->tx(static function (Db $db) use ($amount, $o, $months, $code): int {
            $id = $db->insert('rt_giftcards', ['code' => $code, 'balance' => round($amount, 2), 'initial' => round($amount, 2), 'status' => 'active',
                'customer_name' => self::s($o['customer_name'] ?? null, 200), 'email' => self::s($o['email'] ?? null, 160), 'phone' => self::s($o['phone'] ?? null, 40),
                'expires_at' => $months > 0 ? date('Y-m-d', strtotime('+' . $months . ' months')) : null, 'source' => self::s($o['source'] ?? 'manual', 12), 'external' => 0,
                'note' => self::s($o['note'] ?? null, 250), 'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now()]);
            $db->insert('rt_gc_moves', ['card_id' => $id, 'at' => now(), 'type' => 'issue', 'amount' => round($amount, 2), 'balance_after' => round($amount, 2),
                'ref' => self::s($o['ref'] ?? null, 60), 'user_id' => Auth::id(), 'note' => self::s($o['note'] ?? null, 250)]);
            return $id;
        });
        Audit::log('giftcard.issued', $code, ['amount' => $amount, 'source' => $o['source'] ?? 'manual'], 'Έκδοση gift card ' . $code . ' · ' . money($amount), 'info', 'returns');
        return self::get($id);
    }

    /** Καταχώριση υπάρχουσας κάρτας (π.χ. του e-shop) με υπόλοιπο 0, για επαναφόρτιση. */
    public static function register(string $code, array $o = []): array
    {
        $code = self::normalize($code);
        if (strlen($code) < 4) {
            throw new \RuntimeException('Μη έγκυρος κωδικός gift card.');
        }
        if ($c = self::find($code)) {
            return $c;
        }
        $id = App::db()->insert('rt_giftcards', ['code' => $code, 'balance' => 0, 'initial' => 0, 'status' => 'active', 'customer_name' => self::s($o['customer_name'] ?? null, 200),
            'email' => self::s($o['email'] ?? null, 160), 'phone' => self::s($o['phone'] ?? null, 40), 'expires_at' => null, 'source' => 'external', 'external' => 1,
            'note' => 'Κάρτα που εκδόθηκε εκτός εφαρμογής', 'created_by' => Auth::id(), 'created_at' => now(), 'updated_at' => now()]);
        App::db()->insert('rt_gc_moves', ['card_id' => $id, 'at' => now(), 'type' => 'register', 'amount' => 0, 'balance_after' => 0, 'ref' => null, 'user_id' => Auth::id(), 'note' => null]);
        return self::get($id);
    }

    /**
     * Κίνηση υπολοίπου: recharge (+), redeem (−, έως το υπόλοιπο), adjust (±), cancel (μηδενισμός).
     * Η επαναφόρτιση ληγμένης κάρτας ανανεώνει τη λήξη.
     */
    public static function move(int $id, string $type, float $amount, ?string $ref = null, ?string $note = null): array
    {
        if (!isset(self::MOVES[$type]) || in_array($type, ['issue', 'register'], true)) {
            throw new \RuntimeException('Άγνωστη κίνηση.');
        }
        $amount = round($amount, 2);
        $card = App::db()->tx(static function (Db $db) use ($id, $type, $amount, $ref, $note): array {
            $c = $db->one('SELECT * FROM rt_giftcards WHERE tenant_id = {T} AND id = ?', [$id]) ?? throw new \RuntimeException('Η gift card δεν βρέθηκε.');
            $bal = (float) $c['balance'];
            $delta = match ($type) {
                'recharge' => abs($amount),
                'redeem' => -abs($amount),
                'adjust' => $amount,
                'cancel' => -$bal,
            };
            if ($type !== 'cancel' && abs($delta) < 0.005) {
                throw new \RuntimeException('Το ποσό πρέπει να είναι διάφορο του 0.');
            }
            if ($type === 'redeem' && $c['status'] === 'blocked') {
                throw new \RuntimeException('Η gift card είναι μπλοκαρισμένη.');
            }
            if ($type === 'redeem' && $c['expires_at'] && $c['expires_at'] < date('Y-m-d')) {
                throw new \RuntimeException('Η gift card έχει λήξει (' . date('d/m/Y', strtotime((string) $c['expires_at'])) . ').');
            }
            if ($bal + $delta < -0.005) {
                throw new \RuntimeException('Το υπόλοιπο είναι ' . money($bal) . '.');
            }
            $new = round($bal + $delta, 2);
            $upd = ['balance' => $new, 'updated_at' => now()];
            $months = Refunds::config()['giftcard']['months'];
            if ($type === 'recharge' && $months > 0 && (!$c['expires_at'] || $c['expires_at'] < date('Y-m-d', strtotime('+' . $months . ' months'))) && !$c['external']) {
                $upd['expires_at'] = date('Y-m-d', strtotime('+' . $months . ' months'));
            }
            $db->update('rt_giftcards', $upd, 'id = ?', [$id]);
            $db->insert('rt_gc_moves', ['card_id' => $id, 'at' => now(), 'type' => $type, 'amount' => $delta, 'balance_after' => $new,
                'ref' => self::s($ref, 60), 'user_id' => Auth::id(), 'note' => self::s($note, 250)]);
            return $c;
        });
        $c = self::get($id);
        Audit::log('giftcard.' . $type, $c['code'], ['amount' => $amount, 'balance' => $c['balance']], self::MOVES[$type] . ' gift card ' . $c['code'] . ' · υπόλοιπο ' . money($c['balance']), 'info', 'returns');
        return $c;
    }

    public static function setStatus(int $id, bool $blocked): void
    {
        $c = self::get($id) ?? throw new \RuntimeException('Η gift card δεν βρέθηκε.');
        App::db()->update('rt_giftcards', ['status' => $blocked ? 'blocked' : 'active', 'updated_at' => now()], 'id = ?', [$id]);
        Audit::log('giftcard.' . ($blocked ? 'blocked' : 'unblocked'), $c['code'], [], ($blocked ? 'Μπλοκάρισμα' : 'Ξεμπλοκάρισμα') . ' gift card ' . $c['code'], 'warn', 'returns');
    }

    /** @return list<array> */
    public static function moves(int $id): array
    {
        return App::db()->all('SELECT m.*, u.name AS user_name FROM rt_gc_moves m LEFT JOIN users u ON u.tenant_id = {T} AND u.id = m.user_id
            WHERE m.tenant_id = {T} AND m.card_id = ? ORDER BY m.id DESC', [$id]);
    }

    /** Λίστα: q (κωδικός, πελάτης, email, τηλέφωνο), state (active · empty · expired · blocked · all). @return list<array> */
    public static function list(array $f, int $limit = 300): array
    {
        $w = ['g.tenant_id = {T}'];
        $p = [];
        if (($q = trim((string) ($f['q'] ?? ''))) !== '') {
            $like = '%' . str_replace(['%', '_'], '', $q) . '%';
            $w[] = '(g.code LIKE ? OR REPLACE(g.code, \'-\', \'\') LIKE ? OR g.customer_name LIKE ? OR g.email LIKE ? OR g.phone LIKE ?)';
            array_push($p, $like, '%' . str_replace('-', '', strtoupper($q)) . '%', $like, $like, $like);
        }
        $today = date('Y-m-d');
        match ((string) ($f['state'] ?? 'active')) {
            'active' => [$w[] = "g.status = 'active' AND g.balance > 0 AND (g.expires_at IS NULL OR g.expires_at >= ?)", $p[] = $today],
            'empty' => $w[] = 'g.balance <= 0',
            'expired' => [$w[] = 'g.expires_at < ? AND g.balance > 0', $p[] = $today],
            'blocked' => $w[] = "g.status = 'blocked'",
            default => null,
        };
        $rows = App::db()->all('SELECT g.* FROM rt_giftcards g WHERE ' . implode(' AND ', $w) . ' ORDER BY g.id DESC LIMIT ' . (int) $limit, $p);
        return array_map([self::class, 'decorate'], $rows);
    }

    /** Σύνολα: ενεργό υπόλοιπο (υποχρέωση), πλήθος, που λήγουν σε 30 ημέρες. */
    public static function stats(): array
    {
        $today = date('Y-m-d');
        $db = App::db();
        $s = $db->one("SELECT COUNT(*) n, COALESCE(SUM(balance), 0) balance FROM rt_giftcards WHERE tenant_id = {T} AND status = 'active' AND balance > 0 AND (expires_at IS NULL OR expires_at >= ?)", [$today]) ?? [];
        $s['expiring'] = (int) $db->value("SELECT COUNT(*) FROM rt_giftcards WHERE tenant_id = {T} AND status = 'active' AND balance > 0 AND expires_at BETWEEN ? AND ?", [$today, date('Y-m-d', strtotime('+30 days'))]);
        $s['issued30'] = (float) $db->value("SELECT COALESCE(SUM(amount), 0) FROM rt_gc_moves WHERE tenant_id = {T} AND type IN ('issue', 'recharge') AND at >= ?", [date('Y-m-d H:i:s', strtotime('-30 days'))]);
        $s['redeemed30'] = -(float) $db->value("SELECT COALESCE(SUM(amount), 0) FROM rt_gc_moves WHERE tenant_id = {T} AND type = 'redeem' AND at >= ?", [date('Y-m-d H:i:s', strtotime('-30 days'))]);
        return $s;
    }

    private static function s(mixed $v, int $n): ?string
    {
        $v = trim((string) $v);
        return $v !== '' ? mb_substr($v, 0, $n) : null;
    }
}
