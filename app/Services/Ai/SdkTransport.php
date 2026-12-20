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
        if (!class_exists(\Anthropic\Client::class) && is_file(ROOT . '/vendor/autoload.php')) {
            require_once ROOT . '/vendor/autoload.php';
        }
        return class_exists(\Anthropic\Client::class);
    }

    public function send(array $req): array
    {
        if (!self::available()) {
            throw new \RuntimeException('Λείπει το Anthropic PHP SDK (vendor).');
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
