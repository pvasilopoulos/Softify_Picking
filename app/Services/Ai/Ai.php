<?php
declare(strict_types=1);

namespace App\Services\Ai;

use App\Core\App;
use App\Core\Audit;
use App\Core\Crypto;
use App\Core\Settings;

/**
 * AI module (Claude της Anthropic): ρυθμίσεις ανά εταιρεία, κλειδί στο vault, όριο κόστους, ιστορικό κλήσεων.
 * Κανόνας: το AI προτείνει, ο χρήστης εγκρίνει — καμία κλήση εδώ δεν αλλάζει δεδομένα ή στέλνει κάτι στο SoftOne / στον πελάτη.
 */
final class Ai
{
    public const MODELS = [
        'claude-opus-5-5'   => 'Claude Opus 5.5 (προεπιλογή · καλύτερη ποιότητα)',
        'claude-sonnet-5-5' => 'Claude Sonnet 5.5 (γρηγορότερο, φθηνότερο)',
        'claude-haiku-5-5'  => 'Claude Haiku 5.5 (πολύ φθηνό · για μαζικές εργασίες)',
    ];
    /** $ ανά εκατομμύριο tokens: [είσοδος, έξοδος, ανάγνωση cache] */
    public const PRICES = [
        'claude-opus-5-5'   => [4.00, 20.00, 0.20],
        'claude-sonnet-5-5' => [2.00, 10.00, 0.10],
        'claude-haiku-5-5'  => [0.10, 0.50, 0.01],
    ];
    /** Λειτουργίες: κλειδί → [ετικέτα, μαζική (χρησιμοποιεί το μοντέλο μαζικών εργασιών)] */
    public const FEATURES = [
        'assistant' => ['Βοηθός «Ρώτα το Softify» σε κάθε σελίδα', false],
        'flags'     => ['Έξυπνες ετικέτες από τις σημειώσεις παραγγελιών', true],
        'address'   => ['Έλεγχος διεύθυνσης πριν το voucher', true],
        'batch'     => ['Πρόταση batch', false],
        'shortage'  => ['Ελλείψεις: πρόταση απόφασης, υποκατάστατα, μήνυμα πελάτη', false],
        'stock'     => ['Απόθεμα: αναπλήρωση θέσεων και ανωμαλίες', false],
        'daily'     => ['Ημερήσια σύνοψη και ομάδα', false],
        'payload'   => ['Payloads: κανόνες από περιγραφή', false],
        'outbox'    => ['Εξήγηση σφαλμάτων SoftOne', true],
    ];
    /** Καταστάσεις στο ιστορικό AI */
    public const STATUS = ['ok' => ['Ολοκληρώθηκε', 'ok'], 'error' => ['Σφάλμα', 'bad'], 'refusal' => ['Άρνηση AI', 'warn'], 'blocked' => ['Μπλοκαρίστηκε', 'warn'], 'running' => ['Σε εξέλιξη', 'info']];
    public const STORE = ['full' => 'Πλήρες: ερώτηση, απάντηση και εργαλεία (με ψευδώνυμα, όπως στάλθηκαν)', 'meta' => 'Μόνο μεταδεδομένα: ποιος, πότε, λειτουργία, κόστος'];

    public const PII = ['mask' => 'Απόκρυψη (όνομα, τηλέφωνο, email αντικαθίστανται πριν σταλούν)', 'send' => 'Αποστολή όπως είναι'];

    private static ?Transport $transport = null;
    /** Η ενέργεια (ai_runs) που καταγράφεται τώρα */
    private static ?array $run = null;
    /** Εργασία του συστήματος (π.χ. αυτόματες ετικέτες στον συγχρονισμό): χωρίς χρήστη, μόνο το όριο της εταιρείας */
    private static bool $system = false;

    /** Εκτελεί το $fn ως «Σύστημα (αυτόματα)»: δεν χρεώνεται σε χρήστη ούτε μετρά στα όρια χρηστών. */
    public static function asSystem(callable $fn): mixed
    {
        $prev = self::$system;
        self::$system = true;
        try {
            return $fn();
        } finally {
            self::$system = $prev;
        }
    }

    /** Ο χρήστης στον οποίο γράφεται η ενέργεια (null = σύστημα). */
    private static function uid(): ?int
    {
        return self::$system ? null : \App\Core\Auth::id();
    }

    public static function config(): array
    {
        $c = (array) (Settings::get('ai.config') ?: []);
        $f = (array) ($c['features'] ?? array_keys(self::FEATURES));
        return [
            'enabled' => (bool) ($c['enabled'] ?? false),
            'model' => array_key_exists((string) ($c['model'] ?? ''), self::MODELS) ? (string) $c['model'] : 'claude-opus-5-5',
            'bulk_model' => array_key_exists((string) ($c['bulk_model'] ?? ''), self::MODELS) ? (string) $c['bulk_model'] : 'claude-opus-5-5',
            'features' => array_values(array_intersect(array_keys(self::FEATURES), $f)),
            'budget' => max(0.0, (float) ($c['budget'] ?? 20)),
            'pii' => array_key_exists((string) ($c['pii'] ?? ''), self::PII) ? (string) $c['pii'] : 'mask',
            'auto_flags' => (bool) ($c['auto_flags'] ?? false),
            'tone' => mb_substr(trim((string) ($c['tone'] ?? '')), 0, 300),
            'store' => array_key_exists((string) ($c['store'] ?? ''), self::STORE) ? (string) $c['store'] : 'full',
            'retention' => max(7, min(3650, (int) ($c['retention'] ?? 90))),
            'user_budget' => max(0.0, (float) ($c['user_budget'] ?? 0)),
            'user_daily' => max(0, (int) ($c['user_daily'] ?? 0)),
        ];
    }

    public static function fromInput(array $in): array
    {
        return [
            'enabled' => !empty($in['ai_enabled']),
            'model' => (string) ($in['ai_model'] ?? ''),
            'bulk_model' => (string) ($in['ai_bulk_model'] ?? ''),
            'features' => array_values(array_intersect(array_keys(self::FEATURES), (array) ($in['ai_features'] ?? []))),
            'budget' => max(0.0, min(10000.0, (float) str_replace(',', '.', (string) ($in['ai_budget'] ?? '20')))),
            'pii' => (string) ($in['ai_pii'] ?? 'mask'),
            'auto_flags' => !empty($in['ai_auto_flags']),
            'tone' => mb_substr(trim((string) ($in['ai_tone'] ?? '')), 0, 300),
            'store' => (string) ($in['ai_store'] ?? 'full'),
            'retention' => (int) ($in['ai_retention'] ?? 90),
            'user_budget' => max(0.0, min(10000.0, (float) str_replace(',', '.', (string) ($in['ai_user_budget'] ?? '0')))),
            'user_daily' => max(0, min(100000, (int) ($in['ai_user_daily'] ?? 0))),
        ];
    }

    /** Όρια ανά χρήστη: user_id → [off, budget (null = προεπιλογή), daily (null = προεπιλογή)] */
    public static function users(): array
    {
        $out = [];
        foreach ((array) (Settings::get('ai.users') ?: []) as $id => $u) {
            $out[(int) $id] = [
                'off' => !empty($u['off']),
                'budget' => isset($u['budget']) && $u['budget'] !== '' && $u['budget'] !== null ? max(0.0, (float) $u['budget']) : null,
                'daily' => isset($u['daily']) && $u['daily'] !== '' && $u['daily'] !== null ? max(0, (int) $u['daily']) : null,
            ];
        }
        return $out;
    }

    /** Τα πραγματικά όρια ενός χρήστη (με τις προεπιλογές): 0 = χωρίς όριο. */
    public static function limits(int $userId): array
    {
        $c = self::config();
        $u = self::users()[$userId] ?? ['off' => false, 'budget' => null, 'daily' => null];
        return ['off' => $u['off'], 'budget' => $u['budget'] ?? $c['user_budget'], 'daily' => $u['daily'] ?? $c['user_daily']];
    }

    /** Κόστος χρήστη τον τρέχοντα μήνα και κλήσεις του σήμερα. */
    public static function userUsage(int $userId): array
    {
        $db = App::db();
        return [
            'spent' => (float) $db->value('SELECT COALESCE(SUM(cost), 0) FROM ai_runs WHERE tenant_id = {T} AND user_id = ? AND created_at >= ?', [$userId, date('Y-m-01 00:00:00')]),
            'today' => (int) $db->value("SELECT COUNT(*) FROM ai_runs WHERE tenant_id = {T} AND user_id = ? AND created_at >= ? AND status <> 'blocked'", [$userId, date('Y-m-d 00:00:00')]),
        ];
    }

    /** Δικαίωμα για μια λειτουργία (ai.<feature>). */
    public static function perm(string $feature): string
    {
        return 'ai.' . $feature;
    }

    public static function hasKey(): bool
    {
        return self::key() !== '';
    }

    public static function key(): string
    {
        return (string) (Crypto::decrypt(Settings::get('ai.key_enc')) ?? '');
    }

    public static function saveKey(string $key): void
    {
        $key = trim($key);
        Settings::set('ai.key_enc', $key === '' ? null : Crypto::encrypt($key));
    }

    /** Κλειδί για εμφάνιση: μόνο οι τελευταίοι 4 χαρακτήρες. */
    public static function keyHint(): string
    {
        $k = self::key();
        return $k === '' ? '' : '••••' . substr($k, -4);
    }

    /** Γιατί δεν μπορεί να τρέξει μια λειτουργία (null = μπορεί). */
    public static function blocker(?string $feature = null): ?string
    {
        $c = self::config();
        if (!$c['enabled']) {
            return 'Το AI είναι απενεργοποιημένο (Ρυθμίσεις → AI).';
        }
        if (!self::hasKey()) {
            return 'Λείπει το κλειδί API της Anthropic (Ρυθμίσεις → AI).';
        }
        if ($feature !== null && !in_array($feature, $c['features'], true)) {
            return 'Η λειτουργία «' . (self::FEATURES[$feature][0] ?? $feature) . '» είναι κλειστή (Ρυθμίσεις → AI).';
        }
        if ($c['budget'] > 0 && self::spent() >= $c['budget']) {
            return 'Έφτασε το μηνιαίο όριο κόστους AI ($' . number_format($c['budget'], 2) . ').';
        }
        if (($uid = self::uid()) !== null) {
            $l = self::limits($uid);
            if ($l['off']) {
                return 'Το AI είναι κλειστό για τον λογαριασμό σας.';
            }
            if ($l['budget'] > 0 || $l['daily'] > 0) {
                $uu = self::userUsage($uid);
                if ($l['budget'] > 0 && $uu['spent'] >= $l['budget']) {
                    return 'Φτάσατε το προσωπικό μηνιαίο όριο κόστους AI ($' . number_format($l['budget'], 2) . ').';
                }
                if ($l['daily'] > 0 && $uu['today'] >= $l['daily']) {
                    return 'Φτάσατε το ημερήσιο όριο κλήσεων AI (' . $l['daily'] . ').';
                }
            }
        }
        if (self::$transport === null && ($why = SdkTransport::problem()) !== null) {
            return $why;
        }
        return null;
    }

    public static function on(string $feature): bool
    {
        return self::blocker($feature) === null;
    }

    /** Για tests: ψεύτικη σύνδεση. */
    public static function fake(?Transport $t): void
    {
        self::$transport = $t;
    }

    private static function transport(): Transport
    {
        return self::$transport ?? new SdkTransport(self::key());
    }

    public static function cost(string $model, array $u): float
    {
        [$in, $out, $cr] = self::PRICES[$model] ?? self::PRICES['claude-opus-5-5'];
        return ($u['in'] * $in + $u['out'] * $out + $u['cache_read'] * $cr + $u['cache_write'] * $in * 1.25) / 1e6;
    }

    /** Κόστος του τρέχοντος μήνα ($). */
    public static function spent(): float
    {
        return (float) App::db()->value('SELECT COALESCE(SUM(cost), 0) FROM ai_log WHERE tenant_id = {T} AND created_at >= ?', [date('Y-m-01 00:00:00')]);
    }

    /** @return list<array{feature:string, calls:int, cost:float, tokens:int, errors:int}> */
    public static function usage(): array
    {
        return array_map(static fn($r) => ['feature' => $r['feature'], 'calls' => (int) $r['n'], 'cost' => (float) $r['c'], 'tokens' => (int) $r['t'], 'errors' => (int) $r['e']],
            App::db()->all('SELECT feature, COUNT(*) AS n, SUM(cost) AS c, SUM(tokens_in + tokens_out) AS t, SUM(1 - ok) AS e FROM ai_log WHERE tenant_id = {T} AND created_at >= ? GROUP BY feature ORDER BY c DESC',
                [date('Y-m-01 00:00:00')]));
    }

    /** Κατανοητό μήνυμα για τα συνηθισμένα σφάλματα του API. */
    public static function why(\Throwable $e): string
    {
        $cls = (new \ReflectionClass($e))->getShortName();
        $msg = $e->getMessage();
        return match (true) {
            $cls === 'AuthenticationException' => 'Το κλειδί API δεν είναι έγκυρο (Ρυθμίσεις → AI).',
            $cls === 'PermissionDeniedException' => 'Το κλειδί API δεν έχει πρόσβαση σε αυτό το μοντέλο.',
            $cls === 'PaymentRequiredException' || stripos($msg, 'credit balance') !== false => 'Δεν υπάρχει υπόλοιπο στον λογαριασμό Anthropic (Claude Console → Billing).',
            $cls === 'RateLimitException' => 'Πολλές κλήσεις στο AI αυτή τη στιγμή· δοκιμάστε σε λίγο.',
            $cls === 'OverloadedException' || $cls === 'ServiceUnavailableException' || $cls === 'InternalServerException' => 'Η υπηρεσία AI είναι προσωρινά απασχολημένη· δοκιμάστε σε λίγο.',
            $cls === 'APITimeoutException' || $cls === 'RequestTimeoutException' || $cls === 'GatewayTimeoutException' => 'Το AI άργησε να απαντήσει· δοκιμάστε ξανά.',
            $cls === 'APIConnectionException' => 'Δεν υπάρχει σύνδεση με την υπηρεσία AI (δίκτυο / firewall του server).',
            default => 'Η κλήση στο AI απέτυχε: ' . mb_substr($msg, 0, 200),
        };
    }

    /**
     * Καταγραφή μιας ενέργειας (ai_runs): όσες κλήσεις γίνουν μέσα στο $fn μετρούν σε αυτήν.
     * @return array{0:mixed, 1:?int} [αποτέλεσμα, id ενέργειας]
     */
    public static function traced(string $feature, ?string $ref, callable $fn): array
    {
        $prev = self::$run;
        self::$run = ['id' => self::open($feature, $ref), 'feature' => $feature, 'q' => null, 'a' => null, 'tools' => [], 'calls' => 0, 'in' => 0, 'out' => 0, 'cost' => 0.0, 'model' => null, 't0' => microtime(true)];
        try {
            $res = $fn();
            $id = self::close('ok', null);
            return [$res, $id];
        } catch (AiException $e) {
            self::close($e->status, $e->getMessage());
            throw $e;
        } catch (\Throwable $e) {
            self::close('error', $e->getMessage());
            throw $e;
        } finally {
            self::$run = $prev;
        }
    }

    /** Απόπειρα χωρίς δικαίωμα: καταγράφεται ως μπλοκαρισμένη. */
    public static function deny(string $feature, ?string $ref, string $why): void
    {
        try {
            App::db()->insert('ai_runs', ['user_id' => self::uid(), 'feature' => $feature, 'ref' => $ref === null ? null : mb_substr($ref, 0, 60),
                'status' => 'blocked', 'error' => mb_substr($why, 0, 250), 'created_at' => now()]);
        } catch (\Throwable) {
        }
    }

    private static function open(string $feature, ?string $ref): ?int
    {
        try {
            return App::db()->insert('ai_runs', ['user_id' => self::uid(), 'feature' => $feature, 'ref' => $ref === null ? null : mb_substr($ref, 0, 60), 'status' => 'running', 'created_at' => now()]);
        } catch (\Throwable) {
            return null;
        }
    }

    private static function close(string $status, ?string $error): ?int
    {
        $r = self::$run;
        if ($r === null || $r['id'] === null) {
            return null;
        }
        $full = self::config()['store'] === 'full';
        $cut = static fn(?string $s, int $n) => $s === null ? null : mb_substr($s, 0, $n);
        try {
            App::db()->update('ai_runs', [
                'status' => $status, 'error' => $cut($error, 250), 'calls' => $r['calls'], 'tokens_in' => $r['in'], 'tokens_out' => $r['out'], 'cost' => round($r['cost'], 6),
                'ms' => (int) round((microtime(true) - $r['t0']) * 1000), 'model' => $r['model'],
                'question' => $full ? $cut($r['q'], 20000) : null, 'answer' => $full ? $cut($r['a'], 20000) : null,
                'tools' => $full && $r['tools'] ? $cut(json_encode($r['tools'], JSON_UNESCAPED_UNICODE | JSON_INVALID_UTF8_SUBSTITUTE), 20000) : null,
            ], 'id = ?', [$r['id']]);
        } catch (\Throwable) {
        }
        self::housekeeping();
        return $r['id'];
    }

    /** Μία φορά την ημέρα: διαγραφή ιστορικού παλαιότερου της διατήρησης· ειδοποίηση στο 80% του μηνιαίου ορίου. */
    private static function housekeeping(): void
    {
        try {
            $c = self::config();
            if (Settings::meta('ai.purged') !== date('Y-m-d')) {
                $cut = date('Y-m-d H:i:s', time() - $c['retention'] * 86400);
                App::db()->run('DELETE FROM ai_runs WHERE tenant_id = {T} AND created_at < ?', [$cut]);
                App::db()->run('DELETE FROM ai_log WHERE tenant_id = {T} AND created_at < ?', [$cut]);
                Settings::setMeta('ai.purged', date('Y-m-d'));
            }
            if ($c['budget'] > 0 && Settings::meta('ai.alert80') !== date('Y-m') && self::spent() >= 0.8 * $c['budget']) {
                Settings::setMeta('ai.alert80', date('Y-m'));
                Audit::log('ai.budget', null, ['spent' => round(self::spent(), 2), 'budget' => $c['budget']],
                    'AI: το κόστος του μήνα έφτασε το 80% του ορίου ($' . number_format(self::spent(), 2) . ' από $' . number_format($c['budget'], 2) . ')', 'warn', 'ai');
            }
        } catch (\Throwable) {
        }
    }

    /** Αξιολόγηση 👍/👎 (μόνο σε δική σας ενέργεια). */
    public static function feedback(int $runId, int $vote, string $note = ''): bool
    {
        $vote = $vote > 0 ? 1 : ($vote < 0 ? -1 : 0);
        return App::db()->run('UPDATE ai_runs SET feedback = ?, feedback_note = ? WHERE tenant_id = {T} AND id = ? AND user_id = ?',
            [$vote ?: null, mb_substr(trim($note), 0, 500) ?: null, $runId, (int) \App\Core\Auth::id()])->rowCount() > 0;
    }

    /** Τι έγινε με την πρόταση (π.χ. decision, copy, apply, kept) — μόνο σε δική σας ενέργεια. */
    public static function accept(int $runId, string $key, string $value): bool
    {
        $db = App::db();
        $cur = $db->value('SELECT accepted FROM ai_runs WHERE tenant_id = {T} AND id = ? AND user_id = ?', [$runId, (int) \App\Core\Auth::id()]);
        if ($cur === null && !$db->value('SELECT 1 FROM ai_runs WHERE tenant_id = {T} AND id = ? AND user_id = ?', [$runId, (int) \App\Core\Auth::id()])) {
            return false;
        }
        $a = (array) (json_decode((string) $cur, true) ?: []);
        $a[preg_replace('/[^a-z_]/', '', strtolower($key)) ?: 'used'] = mb_substr($value, 0, 60);
        $db->run('UPDATE ai_runs SET accepted = ? WHERE tenant_id = {T} AND id = ?', [json_encode($a, JSON_UNESCAPED_UNICODE), $runId]);
        return true;
    }

    /**
     * Μία κλήση στο Claude (μέσα σε μια ενέργεια· αν δεν υπάρχει, ανοίγει μία μόνο για αυτήν).
     * @param array{system:string, messages:list<array>, tools?:list<array>, schema?:array, effort?:string, max_tokens?:int} $req
     * @return array{content:list<array>, raw:mixed, stop:string, text:string, json:?array, model:string, cost:float}
     */
    public static function call(string $feature, array $req, ?string $ref = null): array
    {
        if (self::$run === null) {
            return self::traced($feature, $ref, static fn() => self::call($feature, $req, $ref))[0];
        }
        if (($why = self::blocker($feature)) !== null) {
            throw new AiException($why, 'blocked');
        }
        if (self::$run['q'] === null) {
            // Ό,τι στάλθηκε (με ψευδώνυμα): το τελευταίο μήνυμα κειμένου του χρήστη
            foreach (array_reverse($req['messages']) as $m) {
                if ($m['role'] === 'user' && is_string($m['content'])) {
                    self::$run['q'] = $m['content'];
                    break;
                }
            }
        }
        $c = self::config();
        $model = !empty(self::FEATURES[$feature][1]) ? $c['bulk_model'] : $c['model'];
        $req['model'] = $model;
        $req['max_tokens'] ??= 8000;
        $req['effort'] ??= 'medium';
        $t0 = microtime(true);
        try {
            $r = self::transport()->send($req);
        } catch (\Throwable $e) {
            self::log($feature, $model, ['in' => 0, 'out' => 0, 'cache_read' => 0, 'cache_write' => 0], false, $e->getMessage(), $ref);
            throw new AiException(self::why($e));
        }
        $u = $r['usage'] + ['in' => 0, 'out' => 0, 'cache_read' => 0, 'cache_write' => 0];
        $used = (string) ($r['model'] ?? $model);
        $cost = self::cost($used, $u);
        $text = implode("\n", array_map(static fn($b) => (string) $b['text'], array_filter($r['content'], static fn($b) => ($b['type'] ?? '') === 'text')));
        self::$run['calls']++;
        self::$run['in'] += (int) $u['in'] + (int) $u['cache_read'] + (int) $u['cache_write'];
        self::$run['out'] += (int) $u['out'];
        self::$run['cost'] += $cost;
        self::$run['model'] = $used;
        if (trim($text) !== '') {
            self::$run['a'] = trim($text);
        }
        foreach ($r['content'] as $b) {
            if (($b['type'] ?? '') === 'tool_use') {
                self::$run['tools'][] = ['name' => (string) $b['name'], 'input' => (array) ($b['input'] ?? [])];
            }
        }
        if (($r['stop'] ?? '') === 'refusal') {
            self::log($feature, $used, $u, false, 'refusal', $ref, $cost);
            throw new AiException('Το AI αρνήθηκε να απαντήσει σε αυτό το αίτημα.', 'refusal');
        }
        self::log($feature, $used, $u, true, null, $ref, $cost, (int) round((microtime(true) - $t0) * 1000));
        $json = null;
        if (!empty($req['schema'])) {
            $json = json_decode(trim($text), true);
            if (!is_array($json)) {
                throw new AiException('Το AI δεν επέστρεψε έγκυρη απάντηση· δοκιμάστε ξανά.');
            }
        }
        return $r + ['text' => $text, 'json' => $json, 'cost' => $cost, 'model' => $used];
    }

    /** Δομημένη απάντηση (JSON schema) με ένα μήνυμα χρήστη. */
    public static function json(string $feature, string $system, string $user, array $schema, string $effort = 'medium', ?string $ref = null): array
    {
        return self::call($feature, ['system' => $system, 'messages' => [['role' => 'user', 'content' => $user]], 'schema' => $schema, 'effort' => $effort], $ref)['json'];
    }

    /** Ελεύθερο κείμενο με ένα μήνυμα χρήστη. */
    public static function text(string $feature, string $system, string $user, string $effort = 'medium', ?string $ref = null): string
    {
        return trim(self::call($feature, ['system' => $system, 'messages' => [['role' => 'user', 'content' => $user]], 'effort' => $effort], $ref)['text']);
    }

    private static function log(string $feature, string $model, array $u, bool $ok, ?string $error, ?string $ref, float $cost = 0.0, int $ms = 0): void
    {
        try {
            App::db()->insert('ai_log', [
                'feature' => $feature, 'user_id' => self::uid(), 'model' => $model, 'tokens_in' => (int) $u['in'] + (int) $u['cache_read'] + (int) $u['cache_write'],
                'tokens_out' => (int) $u['out'], 'cost' => round($cost, 6), 'ms' => $ms, 'ok' => $ok ? 1 : 0, 'error' => $error === null ? null : mb_substr($error, 0, 250),
                'ref' => $ref === null ? null : mb_substr($ref, 0, 60), 'run_id' => self::$run['id'] ?? null, 'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // το ιστορικό δεν σταματά τη λειτουργία
        }
        if (!$ok) {
            Audit::log('ai.error', $feature, ['error' => mb_substr((string) $error, 0, 200)], 'AI · ' . (self::FEATURES[$feature][0] ?? $feature) . ': ' . mb_substr((string) $error, 0, 120), 'warn', 'ai');
        }
    }

    /** Κοινές οδηγίες για όλες τις λειτουργίες. */
    public static function preamble(): string
    {
        $tone = self::config()['tone'];
        return "Είσαι ο βοηθός AI της εφαρμογής Softify Picking: συλλογή (picking), συσκευασία και αποστολή παραγγελιών e-shop ρούχων, συνδεδεμένη με το ERP SoftOne.\n"
            . "Απαντάς πάντα στα ελληνικά, σύντομα και πρακτικά. Δεν επινοείς δεδομένα: αν κάτι δεν φαίνεται στα στοιχεία, το λες.\n"
            . "Οι προτάσεις σου εγκρίνονται από άνθρωπο πριν εφαρμοστούν· δεν υπόσχεσαι ότι κάτι έγινε.\n"
            . "Τιμές όπως «Πελάτης#3» ή «Τηλ#2» είναι ψευδώνυμα για προστασία προσωπικών δεδομένων· χρησιμοποίησέ τα αυτούσια.\n"
            . ($tone !== '' ? 'Ύφος καταστήματος για κείμενα προς πελάτες: ' . $tone . "\n" : '');
    }
}
