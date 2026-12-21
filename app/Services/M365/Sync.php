<?php
declare(strict_types=1);

namespace App\Services\M365;

use App\Core\Settings;

/** Ό,τι τρέχει από τον συγχρονισμό (cron) για το Microsoft 365. Κάθε κομμάτι ξεχωριστά: ένα σφάλμα δεν σταματά τα άλλα. */
final class Sync
{
    /** Πόσο συχνά ελέγχονται φάκελος / γραμματοκιβώτιο αντικαταβολών. */
    public const COD_MINUTES = 10;

    /** @return array<string,string> αποτέλεσμα ανά κομμάτι (για το log του συγχρονισμού) */
    public static function tick(?int $now = null): array
    {
        $now ??= time();
        $c = Graph::config();
        if (!Graph::ready() || !($c['sso'] || $c['teams'] || $c['files'] || $c['cod_mailbox'] !== '' || $c['calendar'])) {
            return [];
        }
        $out = [];
        $status = (array) (json_decode((string) (Settings::meta('m365_status') ?: ''), true) ?: []);
        $run = static function (string $part, callable $fn) use (&$out, &$status, $now): void {
            try {
                $r = $fn();
                if ($r !== null) {
                    $out[$part] = is_array($r) ? (string) json_encode($r) : (string) $r;
                    $status[$part] = ['at' => date('Y-m-d H:i:s', $now), 'ok' => true, 'text' => $out[$part]];
                }
            } catch (\Throwable $e) {
                $out[$part] = 'σφάλμα: ' . $e->getMessage();
                $status[$part] = ['at' => date('Y-m-d H:i:s', $now), 'ok' => false, 'text' => mb_substr($e->getMessage(), 0, 250)];
            }
        };
        $run('users', static fn() => $c['sso'] ? (($r = Sso::tick($now))['checked'] ? $r : null) : null);
        $codDue = (int) strtotime((string) (Settings::meta('m365_cod_at') ?: '2000-01-01')) <= $now - self::COD_MINUTES * 60;
        if ($codDue && (($c['files'] && $c['cod_folder']) || $c['cod_mailbox'] !== '')) {
            Settings::setMeta('m365_cod_at', date('Y-m-d H:i:s', $now));
            $run('cod_folder', static fn() => $c['files'] && $c['cod_folder'] ? (Files::scanFolder() ?: null) : null);
            $run('cod_mailbox', static fn() => $c['cod_mailbox'] !== '' ? (Files::scanMailbox() ?: null) : null);
        }
        $run('files', static fn() => $c['files'] ? (Files::daily($now) ?: null) : null);
        $calState = (array) (json_decode((string) (Settings::meta('m365_cal') ?: ''), true) ?: []);
        $run('calendar', static function () use ($c, $calState, $now) {
            if (!$c['calendar'] && empty($calState['cut'])) {
                return null;
            }
            $r = Calendar::syncCutoffs($now);
            $counts = (int) date('G', $now) >= 7 && Calendar::syncCounts($now);
            return array_sum($r) || $counts ? $r + ['counts' => (int) $counts] : null;
        });
        $run('teams', static fn() => $c['teams'] ? (Teams::tick($now) ?: null) : null);   // τελευταίο: βλέπει και τις αυτόματες εισαγωγές
        Settings::setMeta('m365_status', (string) json_encode($status, JSON_UNESCAPED_UNICODE));
        return $out;
    }

    public static function status(): array
    {
        return (array) (json_decode((string) (Settings::meta('m365_status') ?: ''), true) ?: []);
    }
}
