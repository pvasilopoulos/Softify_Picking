<?php
declare(strict_types=1);

namespace App\Services\M365;

use App\Carriers\Http;
use App\Core\App;
use App\Core\Settings;
use App\Services\Cutoff;
use App\Services\Tracking;

/**
 * Ειδοποιήσεις σε κανάλι του Microsoft Teams μέσω webhook (Workflows: «Post to a channel when a webhook request is received»).
 * Ο συγχρονισμός ελέγχει τι άλλαξε από την τελευταία φορά και στέλνει μία κάρτα ανά γεγονός. Την πρώτη φορά απλώς
 * σημειώνει πού βρίσκεται, ώστε να μη στείλει όλο το ιστορικό.
 */
final class Teams
{
    public const EVENTS = [
        'shipments' => 'Αποστολές που θέλουν ενέργεια (ανεπιτυχής επίδοση, επιστροφή)',
        'soft1' => 'Σφάλματα SoftOne (κινήσεις που απέτυχαν ή θέλουν έλεγχο)',
        'shortages' => 'Ελλείψεις που περιμένουν απόφαση',
        'cutoff' => 'Κίνδυνος για την αναχώρηση courier',
        'cod' => 'Διαφορές στις αντικαταβολές',
        'report' => 'Σύνοψη ημέρας (στην ώρα της καθημερινής αναφοράς)',
    ];
    public const MAX_PER_TICK = 8;

    /** Για tests: αντί για αποστολή μαζεύονται εδώ. */
    public static ?array $sent = null;

    public static function active(string $event): bool
    {
        $c = Graph::config();
        return $c['teams'] && in_array($event, $c['teams_events'], true) && (self::$sent !== null || Graph::webhook() !== null);
    }

    /**
     * Κάρτα (Adaptive Card 1.4) με τίτλο, κείμενο, γεγονότα και κουμπί «Άνοιγμα».
     * @param array<string,string> $facts
     */
    public static function card(string $title, string $text, array $facts = [], ?string $path = null, string $tone = 'default'): array
    {
        $body = [['type' => 'TextBlock', 'text' => $title, 'weight' => 'Bolder', 'size' => 'Medium', 'wrap' => true,
            'color' => ['bad' => 'Attention', 'warn' => 'Warning', 'ok' => 'Good'][$tone] ?? 'Default']];
        if ($text !== '') {
            $body[] = ['type' => 'TextBlock', 'text' => $text, 'wrap' => true, 'spacing' => 'Small'];
        }
        if ($facts) {
            $body[] = ['type' => 'FactSet', 'facts' => array_map(static fn($k, $v) => ['title' => (string) $k, 'value' => (string) $v], array_keys($facts), $facts)];
        }
        $body[] = ['type' => 'TextBlock', 'text' => \App\Core\Brand::title(), 'size' => 'Small', 'isSubtle' => true, 'spacing' => 'Medium'];
        $card = ['$schema' => 'http://adaptivecards.io/schemas/adaptive-card.json', 'type' => 'AdaptiveCard', 'version' => '1.4', 'body' => $body];
        $base = Graph::baseUrl();
        if ($path !== null && $base !== '') {
            $card['actions'] = [['type' => 'Action.OpenUrl', 'title' => 'Άνοιγμα', 'url' => $base . $path]];
        }
        return ['type' => 'message', 'attachments' => [['contentType' => 'application/vnd.microsoft.card.adaptive', 'contentUrl' => null, 'content' => $card]]];
    }

    /** Αποστολή κάρτας στο κανάλι. */
    public static function post(array $card): void
    {
        if (self::$sent !== null) {
            self::$sent[] = $card;
            return;
        }
        $url = Graph::webhook() ?? throw new GraphException('Δεν έχει οριστεί webhook καναλιού Teams.');
        $r = Http::send('POST', $url, ['Content-Type: application/json'], (string) json_encode($card, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES), 20);
        if ($r['status'] >= 300) {
            throw new GraphException('Το Teams δεν δέχτηκε το μήνυμα (HTTP ' . $r['status'] . '): ' . mb_substr(strip_tags($r['body']), 0, 150));
        }
    }

    /** Ειδοποίηση για ένα γεγονός, αν είναι ενεργό (δεν πετά εξαίρεση). */
    public static function notify(string $event, string $title, string $text, array $facts = [], ?string $path = null, string $tone = 'default'): bool
    {
        if (!self::active($event)) {
            return false;
        }
        try {
            self::post(self::card($title, $text, $facts, $path, $tone));
            return true;
        } catch (\Throwable $e) {
            Settings::setMeta('m365_teams_error', date('Y-m-d H:i') . ' · ' . mb_substr($e->getMessage(), 0, 200));
            return false;
        }
    }

    /**
     * Από τον συγχρονισμό: τι άλλαξε από τον προηγούμενο έλεγχο.
     * @return int πόσα μηνύματα στάλθηκαν
     */
    public static function tick(?int $now = null): int
    {
        $c = Graph::config();
        if (!$c['teams'] || (self::$sent === null && Graph::webhook() === null)) {
            return 0;
        }
        $now ??= time();
        $db = App::db();
        $st = (array) (json_decode((string) (Settings::meta('m365_teams') ?: ''), true) ?: []);
        $first = !$st;
        $n = 0;
        $send = static function (string $event, string $title, string $text, array $facts = [], ?string $path = null, string $tone = 'default') use (&$n, $first): void {
            if (!$first && $n < self::MAX_PER_TICK && self::notify($event, $title, $text, $facts, $path, $tone)) {
                $n++;
            }
        };

        // Αποστολές: νέα γεγονότα παρακολούθησης προς προβληματική κατάσταση
        $last = (int) ($st['track'] ?? 0);
        foreach ($db->all("SELECT id, ref, data FROM events WHERE tenant_id = {T} AND type = 'track' AND id > ? ORDER BY id LIMIT 200", [$last]) as $e) {
            $last = (int) $e['id'];
            $d = (array) (json_decode((string) $e['data'], true) ?: []);
            if (in_array($d['to'] ?? '', Tracking::PROBLEM, true)) {
                $o = $db->one('SELECT fincode, customer_name, phone FROM orders WHERE tenant_id = {T} AND findoc = ?', [(int) $e['ref']]);
                $send('shipments', Tracking::label($d['to']) . ' · ' . ($d['number'] ?? ''), (string) ($d['text'] ?? ''),
                    array_filter(['Παραγγελία' => $o['fincode'] ?? '', 'Πελάτης' => $o['customer_name'] ?? '', 'Τηλέφωνο' => $o['phone'] ?? '', 'Μεταφορέας' => \App\Carriers\Carriers::name((string) ($d['carrier'] ?? ''))]),
                    '/shipments?tab=problems', 'bad');
            }
        }
        $st['track'] = $first ? (int) $db->value("SELECT COALESCE(MAX(id), 0) FROM events WHERE tenant_id = {T} AND type = 'track'") : $last;

        // SoftOne: κινήσεις που απέτυχαν ή θέλουν έλεγχο
        $last = (int) ($st['outbox'] ?? 0);
        $bad = $db->all("SELECT id, kind, findoc, last_error FROM outbox WHERE tenant_id = {T} AND status IN ('failed', 'uncertain') AND id > ? ORDER BY id LIMIT 50", [$last]);
        if ($bad) {
            $send('soft1', count($bad) === 1 ? 'Σφάλμα SoftOne' : count($bad) . ' σφάλματα SoftOne', mb_substr((string) ($bad[0]['last_error'] ?? ''), 0, 300),
                ['Κινήσεις' => implode(', ', array_unique(array_map(static fn($b) => (string) $b['kind'], $bad)))], '/soft1', 'bad');
        }
        $st['outbox'] = $first ? (int) $db->value('SELECT COALESCE(MAX(id), 0) FROM outbox WHERE tenant_id = {T}') : max($last, (int) (end($bad)['id'] ?? 0));

        // Ελλείψεις χωρίς απόφαση: μόνο όταν αυξάνονται
        try {
            $sh = \App\Services\Shortage::attention();
            if ($sh > (int) ($st['short'] ?? 0)) {
                $send('shortages', $sh . ' ' . ($sh === 1 ? 'παραγγελία περιμένει' : 'παραγγελίες περιμένουν') . ' απόφαση για έλλειψη', 'Μερική αποστολή, αναμονή ή αντικατάσταση.', [], '/issues', 'warn');
            }
            $st['short'] = $sh;
        } catch (\Throwable) {
        }

        // Αναχώρηση courier: λίγο πριν, αν μένουν παραγγελίες
        $today = date('Y-m-d', $now);
        $cutSent = ($st['cut_day'] ?? '') === $today ? (array) ($st['cut'] ?? []) : [];
        foreach (Cutoff::board($now) as $b) {
            $left = $b['at'] !== null ? (int) $b['at'] - $now : null;
            if (!$b['today'] || $left === null || $left < 0 || $left > $c['teams_cutoff_min'] * 60 || in_array($b['code'], $cutSent, true)) {
                continue;
            }
            $rest = (int) $b['todo'] + (int) $b['picking'] + (int) $b['packed'];
            if ($rest > 0) {
                $send('cutoff', $b['name'] . ' φεύγει σε ' . max(1, (int) round($left / 60)) . '′', 'Μένουν ' . $rest . ' παραγγελίες για αυτή την αναχώρηση.',
                    ['Να μαζευτούν' => (string) ((int) $b['todo'] + (int) $b['picking']), 'Για εκτέλεση' => (string) $b['packed'], 'Έφυγαν' => (string) $b['sent']], '/execute', 'warn');
            }
            $cutSent[] = $b['code'];
        }
        $st['cut_day'] = $today;
        $st['cut'] = $cutSent;

        // Αντικαταβολές: νέες εισαγωγές με διαφορές
        $last = (int) ($st['cod'] ?? 0);
        try {
            foreach ($db->all('SELECT * FROM cod_imports WHERE tenant_id = {T} AND id > ? ORDER BY id LIMIT 20', [$last]) as $i) {
                $last = (int) $i['id'];
                $bad = (int) $db->value("SELECT COUNT(*) FROM cod_lines WHERE tenant_id = {T} AND import_id = ? AND result IN ('diff', 'unknown', 'nocod')", [$i['id']]);
                if ($bad > 0) {
                    $send('cod', 'Αντικαταβολές: ' . $bad . ' ' . ($bad === 1 ? 'διαφορά' : 'διαφορές') . ' προς έλεγχο',
                        (string) ($i['filename'] ?? ''), ['Μεταφορέας' => $i['carrier'] ? \App\Carriers\Carriers::name((string) $i['carrier']) : '—', 'Σύνολο' => money($i['total']), 'Διαφορά' => money($i['diff'])],
                        '/cod/imports/' . (int) $i['id'], 'warn');
                }
            }
            $st['cod'] = $first ? (int) $db->value('SELECT COALESCE(MAX(id), 0) FROM cod_imports WHERE tenant_id = {T}') : $last;
        } catch (\Throwable) {
        }

        // Σύνοψη ημέρας στην ώρα της αναφοράς
        $rc = \App\Services\Report::config();
        if (in_array('report', $c['teams_events'], true) && ($st['report'] ?? '') !== $today && in_array((int) date('N', $now), $rc['days'], true) && date('H:i', $now) >= $rc['time']) {
            if (!$first) {
                $d = \App\Services\Report::data($today);
                $f = $d['flow'];
                $t = $d['team']['total'];
                $send('report', 'Σύνοψη ημέρας ' . date('d/m', $now), '', [
                    'Νέες παραγγελίες' => (string) $f['new'], 'Εκτελέστηκαν' => (string) $f['executed'], 'Vouchers' => (string) $f['vouchers'],
                    'Τεμάχια' => qty($f['picked']) . ($t['per_hour'] ? ' (' . $t['per_hour'] . '/ώρα)' : ''), 'Ελλείψεις' => qty($f['short']),
                    'Εκκρεμείς' => (string) $f['open'],
                ], '/dashboard', 'ok');
            }
            $st['report'] = $today;
        }
        Settings::setMeta('m365_teams', (string) json_encode($st));
        return $n;
    }
}
