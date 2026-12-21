<?php
declare(strict_types=1);

namespace App\Services\M365;

use App\Core\App;
use App\Core\Settings;
use App\Services\Cutoff;

/**
 * Κοινό ημερολόγιο Outlook (π.χ. του κοινόχρηστου γραμματοκιβωτίου της αποθήκης):
 *  - Αναχωρήσεις courier ως επαναλαμβανόμενα γεγονότα, που ενημερώνονται όταν αλλάζουν οι ώρες στις Ρυθμίσεις.
 *  - Απογραφή ημέρας: ένα γεγονός με τα είδη και τις ζώνες της λίστας.
 * Τα ids των γεγονότων κρατιούνται στην εφαρμογή· η εφαρμογή αλλάζει μόνο ό,τι δημιούργησε η ίδια.
 */
final class Calendar
{
    public const WHAT = [
        'cutoffs' => 'Αναχωρήσεις courier (επαναλαμβανόμενα)',
        'counts' => 'Απογραφή ημέρας',
    ];
    public const TZ = 'Europe/Athens';
    private const DAYS = [1 => 'monday', 2 => 'tuesday', 3 => 'wednesday', 4 => 'thursday', 5 => 'friday', 6 => 'saturday', 7 => 'sunday'];

    public static function active(string $what): bool
    {
        $c = Graph::config();
        return $c['calendar'] && Graph::ready() && filter_var($c['cal_mailbox'], FILTER_VALIDATE_EMAIL) && in_array($what, $c['cal_what'], true);
    }

    private static function base(): string
    {
        return '/users/' . rawurlencode(Graph::config()['cal_mailbox']) . '/events';
    }

    private static function state(): array
    {
        return (array) (json_decode((string) (Settings::meta('m365_cal') ?: ''), true) ?: []);
    }

    private static function save(array $s): void
    {
        Settings::setMeta('m365_cal', (string) json_encode($s, JSON_UNESCAPED_UNICODE));
    }

    /** Το γεγονός μιας αναχώρησης (επανάληψη εβδομαδιαία στις ημέρες της). */
    public static function cutoffEvent(string $code, string $name, string $time, array $days, ?int $now = null): array
    {
        $now ??= time();
        $start = date('Y-m-d', $now) . 'T' . $time . ':00';
        $end = date('Y-m-d\TH:i:s', strtotime(date('Y-m-d', $now) . ' ' . $time) + 15 * 60);
        return [
            'subject' => 'Αναχώρηση ' . ($name !== '' ? $name : $code),
            'body' => ['contentType' => 'text', 'content' => 'Ώρα παραλαβής από τον μεταφορέα. Οι παραγγελίες πρέπει να είναι έτοιμες ' . Cutoff::buffer() . '′ νωρίτερα. (' . \App\Core\Brand::title() . ')'],
            'start' => ['dateTime' => $start, 'timeZone' => self::TZ], 'end' => ['dateTime' => $end, 'timeZone' => self::TZ],
            'showAs' => 'free', 'isReminderOn' => true, 'reminderMinutesBeforeStart' => max(15, Cutoff::buffer()), 'categories' => ['Softify Picking'],
            'recurrence' => ['pattern' => ['type' => 'weekly', 'interval' => 1, 'daysOfWeek' => array_values(array_map(static fn($d) => self::DAYS[$d], $days)), 'firstDayOfWeek' => 'monday'],
                'range' => ['type' => 'noEnd', 'startDate' => date('Y-m-d', $now)]],
        ];
    }

    /**
     * Συγχρονισμός αναχωρήσεων: νέες → δημιουργία, αλλαγμένες → ενημέρωση, όσες αφαιρέθηκαν → διαγραφή.
     * @return array{created:int, updated:int, deleted:int}
     */
    public static function syncCutoffs(?int $now = null): array
    {
        $out = ['created' => 0, 'updated' => 0, 'deleted' => 0];
        $st = self::state();
        $have = (array) ($st['cut'] ?? []);
        $want = [];
        if (self::active('cutoffs')) {
            $names = [];
            foreach (Cutoff::couriers() as $c) {
                $names[$c['code']] = $c['name'];
            }
            foreach (Cutoff::config() as $code => $c) {
                $code = (string) $code;
                $want[$code] = ['hash' => md5($c['time'] . implode(',', $c['days']) . ($names[$code] ?? '') . Cutoff::buffer()), 'name' => (string) ($names[$code] ?? ''), 'time' => $c['time'], 'days' => $c['days']];
            }
        }
        foreach ($want as $code => $w) {
            $ev = self::cutoffEvent($code, $w['name'], $w['time'], $w['days'], $now);
            if (!isset($have[$code])) {
                $have[$code] = ['id' => (string) Graph::call('POST', self::base(), $ev)['id'], 'hash' => $w['hash']];
                $out['created']++;
            } elseif ($have[$code]['hash'] !== $w['hash']) {
                try {
                    Graph::call('PATCH', self::base() . '/' . rawurlencode((string) $have[$code]['id']), $ev);
                } catch (GraphException $e) {
                    if ($e->getCode() !== 404) {
                        throw $e;
                    }
                    $have[$code]['id'] = (string) Graph::call('POST', self::base(), $ev)['id'];   // σβήστηκε από το Outlook: ξανά
                }
                $have[$code]['hash'] = $w['hash'];
                $out['updated']++;
            }
        }
        foreach (array_diff_key($have, $want) as $code => $h) {
            try {
                Graph::call('DELETE', self::base() . '/' . rawurlencode((string) $h['id']));
            } catch (GraphException $e) {
                if ($e->getCode() !== 404) {
                    throw $e;
                }
            }
            unset($have[$code]);
            $out['deleted']++;
        }
        $st['cut'] = $have;
        self::save($st);
        return $out;
    }

    /** Απογραφή ημέρας: ένα γεγονός όλης της ημέρας με το πλήθος ειδών και τις ζώνες (μία φορά την ημέρα). */
    public static function syncCounts(?int $now = null): bool
    {
        $now ??= time();
        $day = date('Y-m-d', $now);
        $st = self::state();
        if (!self::active('counts') || ($st['counts_day'] ?? '') === $day) {
            return false;
        }
        $rows = App::db()->all("SELECT zone, COUNT(*) n FROM count_tasks WHERE tenant_id = {T} AND status = 'open' AND due <= ? GROUP BY zone ORDER BY zone", [$day]);
        if (!$rows) {
            return false;
        }
        $n = array_sum(array_column($rows, 'n'));
        $zones = implode(', ', array_filter(array_map(static fn($r) => (string) $r['zone'], $rows)));
        Graph::call('POST', self::base(), [
            'subject' => 'Απογραφή: ' . $n . ' είδη' . ($zones !== '' ? ' · ζώνες ' . $zones : ''),
            'body' => ['contentType' => 'text', 'content' => 'Λίστα κυκλικής απογραφής της ημέρας στην εφαρμογή (Απογραφή).'],
            'isAllDay' => true, 'showAs' => 'free', 'isReminderOn' => false, 'categories' => ['Softify Picking'],
            'start' => ['dateTime' => $day . 'T00:00:00', 'timeZone' => self::TZ], 'end' => ['dateTime' => date('Y-m-d', strtotime($day . ' +1 day')) . 'T00:00:00', 'timeZone' => self::TZ],
        ]);
        $st['counts_day'] = $day;
        self::save($st);
        return true;
    }
}
