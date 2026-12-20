<?php
declare(strict_types=1);

namespace App\Services\Ai;

/**
 * Σύνδεση μέσω του επίσημου Anthropic PHP SDK (composer: anthropic-ai/sdk + guzzlehttp/guzzle, φάκελος vendor).
 * Server-side fallback σε άλλο μοντέλο αν το Claude αρνηθεί λόγω ταξινομητών ασφαλείας (fallbacks: default).
 */
final class SdkTransport implements Transport
{
    /** @param ?object $http PSR-18 client (μόνο για tests· κανονικά ο Guzzle που βρίσκει το SDK) */
    public function __construct(private string $key, private ?object $http = null)
    {
    }

    public static function available(): bool
    {
        return self::problem() === null;
    }

    /** Γιατί δεν φορτώνεται το SDK (null = όλα εντάξει): λείπει το vendor, παλιά PHP ή σφάλμα φόρτωσης. */
    public static function problem(): ?string
    {
        static $why = false;
        if ($why !== false) {
            return $why;
        }
        if (class_exists(\Anthropic\Client::class, false)) {
            return $why = null;
        }
        if (!is_file(ROOT . '/vendor/autoload.php')) {
            return $why = 'Λείπει ο φάκελος vendor (Anthropic PHP SDK) στον server: ανεβάστε το τελευταίο πακέτο Plesk, που τον περιέχει, πάνω από το παλιό.';
        }
        if (PHP_VERSION_ID < 80200) {
            return $why = 'Το Anthropic PHP SDK θέλει PHP 8.2 ή νεότερη· ο server τρέχει PHP ' . PHP_VERSION . ' (Plesk → PHP Settings).';
        }
        try {
            require_once ROOT . '/vendor/autoload.php';
        } catch (\Throwable $e) {
            return $why = 'Το Anthropic PHP SDK δεν φορτώθηκε: ' . mb_substr($e->getMessage(), 0, 200);
        }
        if (!class_exists(\Anthropic\Client::class)) {
            return $why = 'Ο φάκελος vendor είναι ελλιπής (λείπει το anthropic-ai/sdk): ανεβάστε ξανά ολόκληρο το πακέτο Plesk.';
        }
        foreach (['curl', 'json', 'mbstring'] as $x) {
            if (!extension_loaded($x)) {
                return $why = 'Λείπει η επέκταση PHP «' . $x . '» στον server (Plesk → PHP Settings).';
            }
        }
        return $why = null;
    }

    public function send(array $req): array
    {
        if (!self::available()) {
            throw new \RuntimeException((string) self::problem());
        }
        $client = new \Anthropic\Client(
            apiKey: $this->key,
            requestOptions: $this->http ? ['transporter' => $this->http, 'maxRetries' => 0] : ['timeout' => 120.0, 'maxRetries' => 2],
        );
        $out = ['effort' => $req['effort'] ?? 'medium'];
        if (!empty($req['schema'])) {
            $out['format'] = ['type' => 'json_schema', 'schema' => $req['schema']];
        }
        $args = [
            'model' => $req['model'],
            'maxTokens' => (int) ($req['max_tokens'] ?? 8000),
            // Σταθερές οδηγίες στην αρχή, με cache: οι επόμενες κλήσεις τις διαβάζουν φθηνότερα
            'system' => [['type' => 'text', 'text' => (string) $req['system'], 'cacheControl' => ['type' => 'ephemeral']]],
            'messages' => $req['messages'],
            'outputConfig' => $out,
        ];
        // Server-side fallback μόνο όπου υποστηρίζεται (όχι στο Haiku)
        if (!str_starts_with((string) $req['model'], 'claude-haiku')) {
            $args['betas'] = ['server-side-fallback-2026-07-01'];
            $args['fallbacks'] = 'default';
        }
        if (!empty($req['tools'])) {
            $args['tools'] = array_map(static fn($t) => ['name' => $t['name'], 'description' => $t['description'], 'inputSchema' => $t['input_schema']], $req['tools']);
        }
        $m = $client->beta->messages->create(...$args);
        $content = [];
        foreach ($m->content as $b) {
            if ($b->type === 'text') {
                $content[] = ['type' => 'text', 'text' => (string) $b->text];
            } elseif ($b->type === 'tool_use') {
                $content[] = ['type' => 'tool_use', 'id' => (string) $b->id, 'name' => (string) $b->name, 'input' => (array) $b->input];
            }
        }
        $u = $m->usage;
        return [
            'content' => $content,
            'raw' => $m->content,
            'stop' => (string) $m->stopReason,
            'model' => (string) ($m->model ?? $req['model']),
            'usage' => [
                'in' => (int) ($u->inputTokens ?? 0), 'out' => (int) ($u->outputTokens ?? 0),
                'cache_read' => (int) ($u->cacheReadInputTokens ?? 0), 'cache_write' => (int) ($u->cacheCreationInputTokens ?? 0),
            ],
        ];
    }
}
