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
    public const PII = ['mask' => 'Απόκρυψη (όνομα, τηλέφωνο, email αντικαθίστανται πριν σταλούν)', 'send' => 'Αποστολή όπως είναι'];

    private static ?Transport $transport = null;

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
        ];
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
        if (self::$transport === null && !SdkTransport::available()) {
            return 'Λείπει το Anthropic PHP SDK (φάκελος vendor) στον server.';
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

    /**
     * Μία κλήση στο Claude.
     * @param array{system:string, messages:list<array>, tools?:list<array>, schema?:array, effort?:string, max_tokens?:int} $req
     * @return array{content:list<array>, raw:mixed, stop:string, text:string, json:?array, model:string, cost:float}
     */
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

    public static function call(string $feature, array $req, ?string $ref = null): array
    {
        if (($why = self::blocker($feature)) !== null) {
            throw new AiException($why);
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
        if (($r['stop'] ?? '') === 'refusal') {
            self::log($feature, $used, $u, false, 'refusal', $ref, $cost);
            throw new AiException('Το AI αρνήθηκε να απαντήσει σε αυτό το αίτημα.');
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
                'feature' => $feature, 'user_id' => \App\Core\Auth::id(), 'model' => $model, 'tokens_in' => (int) $u['in'] + (int) $u['cache_read'] + (int) $u['cache_write'],
                'tokens_out' => (int) $u['out'], 'cost' => round($cost, 6), 'ms' => $ms, 'ok' => $ok ? 1 : 0, 'error' => $error === null ? null : mb_substr($error, 0, 250),
                'ref' => $ref === null ? null : mb_substr($ref, 0, 60), 'created_at' => now(),
            ]);
        } catch (\Throwable) {
            // το ιστορικό δεν σταματά τη λειτουργία
        }
        if (!$ok) {
            Audit::log('ai.error', $feature, ['error' => mb_substr((string) $error, 0, 200)], 'AI · ' . (self::FEATURES[$feature][0] ?? $feature) . ': ' . mb_substr((string) $error, 0, 120), 'warn', 'system');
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
