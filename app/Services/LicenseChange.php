<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;
use App\Core\LicenseIssuer;
use App\Core\Modules;
use App\Core\Settings;
use App\Core\Tenant;

/**
 * Αλλαγές αδειών: σύγκριση τρέχουσας ↔ νέας (αναβάθμιση / υποβάθμιση / ανανέωση), προειδοποιήσεις,
 * πακέτα modules και ιστορικό ανά πελάτη. Η υπογραφή γίνεται πάντα από το LicenseIssuer.
 */
final class LicenseChange
{
    public const KINDS = [
        'new' => ['Νέα άδεια', 'info'], 'upgrade' => ['Αναβάθμιση', 'ok'], 'downgrade' => ['Υποβάθμιση', 'bad'], 'renew' => ['Ανανέωση', 'ok'],
        'change' => ['Αλλαγή', 'warn'], 'reissue' => ['Επανέκδοση', 'muted'],
    ];

    /** Στοιχεία άδειας από τη φόρμα (ίδια μορφή με τα δεδομένα της άδειας). */
    public static function fromInput(array $in): array
    {
        $exp = trim((string) ($in['expires'] ?? ''));
        return [
            'users' => (int) ($in['users'] ?? 0), 'terminals' => (int) ($in['terminals'] ?? 0), 'named' => max(0, (int) ($in['named'] ?? 0)),
            'expires' => $exp !== '' ? $exp : null,
            'modules' => !empty($in['modules_limit']) ? LicenseIssuer::moduleList((array) ($in['modules'] ?? [])) : null,
        ];
    }

    /** Τα δεδομένα μέσα σε ένα κλειδί (χωρίς έλεγχο υπογραφής — μόνο για κλειδιά του δικού μας ιστορικού). */
    public static function payload(string $key): ?array
    {
        $p = explode('.', $key);
        if (count($p) !== 3) {
            return null;
        }
        $d = json_decode((string) base64_decode(strtr($p[1], '-_', '+/'), true), true);
        return is_array($d) ? $d : null;
    }

    /** Σύντομο αναγνωριστικό έκδοσης (για «Αλλαγή» / «Επαναφορά» από το ιστορικό). */
    public static function ref(string $key): string
    {
        return substr(hash('sha256', $key), 0, 12);
    }

    /** Τρέχουσα άδεια (από License::info) σε μορφή σύγκρισης· null = χωρίς έγκυρη άδεια. */
    public static function current(array $info): ?array
    {
        if (empty($info['licensed'])) {
            return null;
        }
        return ['users' => (int) $info['users'], 'terminals' => (int) $info['terminals'], 'named' => (int) $info['named'],
            'expires' => $info['expires'] ?: null, 'modules' => $info['modules'] ?? null, 'customer' => $info['customer'] ?? null];
    }

    /**
     * Τι αλλάζει από την τρέχουσα στη νέα άδεια.
     * @return array{kind:string, rows:list<array{label:string, from:string, to:string, dir:int}>, added:list<string>, removed:list<string>, future:int, text:list<string>}
     */
    public static function compare(?array $cur, array $new): array
    {
        $codes = array_keys(Modules::all());
        $newMods = is_array($new['modules'] ?? null) ? $new['modules'] : $codes;
        if ($cur === null) {
            return ['kind' => 'new', 'rows' => [], 'added' => array_values(array_intersect($codes, $newMods)), 'removed' => [], 'future' => 0,
                'text' => ['Νέα άδεια: ' . (int) $new['users'] . ' χρήστες · ' . (int) $new['terminals'] . ' τερματικά']];
        }
        $curMods = is_array($cur['modules'] ?? null) ? $cur['modules'] : $codes;
        $rows = [];
        $num = static fn(int $v, bool $zeroInf) => $zeroInf && $v === 0 ? INF : $v;
        foreach (['users' => ['Ταυτόχρονοι χρήστες', false], 'terminals' => ['Τερματικά', false], 'named' => ['Ενεργοί λογαριασμοί', true]] as $k => [$label, $inf]) {
            $a = $num((int) ($cur[$k] ?? 0), $inf);
            $b = $num((int) ($new[$k] ?? 0), $inf);
            if ($a !== $b) {
                $rows[] = ['field' => $k, 'label' => $label, 'from' => is_infinite($a) ? 'απεριόριστοι' : (string) $a, 'to' => is_infinite($b) ? 'απεριόριστοι' : (string) $b, 'dir' => $b > $a ? 1 : -1];
            }
        }
        $ea = $cur['expires'] ?? null;
        $eb = $new['expires'] ?? null;
        if ($ea !== $eb) {
            $dir = $eb === null ? 1 : ($ea === null ? -1 : ($eb > $ea ? 1 : -1));
            $rows[] = ['field' => 'expires', 'label' => 'Λήξη', 'from' => $ea ? date('d/m/Y', strtotime($ea)) : 'χωρίς λήξη', 'to' => $eb ? date('d/m/Y', strtotime($eb)) : 'χωρίς λήξη', 'dir' => $dir];
        }
        $added = array_values(array_diff($newMods, $curMods));
        $removed = array_values(array_diff($curMods, $newMods));
        $future = 0;
        $fa = !is_array($cur['modules'] ?? null);
        $fb = !is_array($new['modules'] ?? null);
        if ($fa !== $fb) {
            $future = $fb ? 1 : -1;
            $rows[] = ['field' => 'future', 'label' => 'Modules που θα προστεθούν στο μέλλον', 'from' => $fa ? 'περιλαμβάνονται' : 'όχι', 'to' => $fb ? 'περιλαμβάνονται' : 'όχι', 'dir' => $future];
        }
        $ups = count(array_filter($rows, static fn($r) => $r['dir'] > 0)) + count($added);
        $downs = count(array_filter($rows, static fn($r) => $r['dir'] < 0)) + count($removed);
        $onlyExp = $ups === 1 && !$downs && count($rows) === 1 && $rows[0]['field'] === 'expires';
        $kind = $ups && $downs ? 'change' : ($downs ? 'downgrade' : ($onlyExp ? 'renew' : ($ups ? 'upgrade' : 'reissue')));
        $name = static fn(string $c) => Modules::get($c)['name'] ?? $c;
        $text = array_map(static fn($r) => $r['label'] . ': ' . $r['from'] . ' → ' . $r['to'], $rows);
        foreach ($added as $c) {
            $text[] = '+ ' . $name($c);
        }
        foreach ($removed as $c) {
            $text[] = '− ' . $name($c);
        }
        return ['kind' => $kind, 'rows' => $rows, 'added' => $added, 'removed' => $removed, 'future' => $future, 'text' => $text ?: ['Χωρίς αλλαγές (νέο κλειδί με τα ίδια στοιχεία)']];
    }

    /**
     * Προειδοποιήσεις πριν την έκδοση για εταιρεία: modules που θα κλείσουν, λογαριασμοί/συνδέσεις πάνω από το νέο όριο, λήξη.
     * @return list<string>
     */
    public static function warnings(?int $tenant, ?array $cur, array $new, array $cmp): array
    {
        $out = [];
        if ($tenant !== null) {
            $out = Tenant::as($tenant, static function () use ($new, $cmp) {
                $w = [];
                $db = App::db();
                $off = array_map(static fn($c) => '«' . (Modules::get($c)['name'] ?? $c) . '»', array_values(array_filter($cmp['removed'], [Modules::class, 'on'])));
                if ($off) {
                    $w[] = (count($off) === 1 ? 'Το module ' . $off[0] . ' είναι ενεργό και θα απενεργοποιηθεί.' : 'Τα modules ' . implode(', ', $off) . ' είναι ενεργά και θα απενεργοποιηθούν.')
                        . ' Τα δεδομένα μένουν και επανέρχονται με άδεια που τα περιλαμβάνει.';
                }
                $named = (int) $db->value('SELECT COUNT(*) FROM users WHERE tenant_id = {T} AND active = 1');
                if ((int) $new['named'] > 0 && $named > (int) $new['named']) {
                    $w[] = 'Η εταιρεία έχει ' . $named . ' ενεργούς λογαριασμούς, περισσότερους από το νέο όριο (' . (int) $new['named'] . '). Νέοι λογαριασμοί δεν θα ενεργοποιούνται μέχρι να μειωθούν.';
                }
                $online = (int) $db->value('SELECT COUNT(*) FROM user_sessions WHERE tenant_id = {T} AND ended_at IS NULL');
                if ($online > (int) $new['users']) {
                    $w[] = 'Αυτή τη στιγμή είναι συνδεδεμένοι ' . $online . ' χρήστες· το νέο όριο είναι ' . (int) $new['users'] . '. Οι συνδεδεμένοι δεν αποσυνδέονται, αλλά νέες συνδέσεις θα περιμένουν.';
                }
                return $w;
            });
        }
        if ($new['expires'] && strtotime($new['expires'] . ' 23:59:59') < time()) {
            $out[] = 'Η ημερομηνία λήξης έχει ήδη περάσει.';
        } elseif ($cur && $cur['expires'] !== null && $new['expires'] !== null && $new['expires'] < $cur['expires']) {
            $out[] = 'Η νέα άδεια λήγει νωρίτερα από την τρέχουσα (' . date('d/m/Y', strtotime($cur['expires'])) . ').';
        }
        if (is_array($new['modules']) && !$new['modules']) {
            $out[] = 'Η άδεια δεν περιλαμβάνει κανένα προαιρετικό module (μόνο τη βασική εφαρμογή).';
        }
        return $out;
    }

    // ---------- Πακέτα modules ----------

    /** Πακέτα: ενσωματωμένα (Βασικό, Πλήρες) και όσα αποθηκεύσατε. @return array<string, list<string>> */
    public static function plans(): array
    {
        $codes = array_keys(Modules::all());
        $saved = (array) (Settings::get('license.plans') ?? []);
        $out = ['Βασικό' => [], 'Πλήρες' => $codes];
        foreach ($saved as $n => $mods) {
            $out[(string) $n] = array_values(array_intersect((array) $mods, $codes));
        }
        return $out;
    }

    /** Ονόματα πακέτων που αποθήκευσε ο χρήστης (διαγράφονται). @return list<string> */
    public static function savedPlans(): array
    {
        return array_map('strval', array_keys((array) (Settings::get('license.plans') ?? [])));
    }

    /** @return string|null σφάλμα */
    public static function savePlan(string $name, array $mods): ?string
    {
        $name = trim(preg_replace('/\s+/u', ' ', $name) ?? '');
        if ($name === '' || mb_strlen($name) > 40) {
            return 'Γράψτε όνομα πακέτου (έως 40 χαρακτήρες).';
        }
        if (in_array($name, ['Βασικό', 'Πλήρες'], true)) {
            return 'Το «' . $name . '» είναι ενσωματωμένο πακέτο· διαλέξτε άλλο όνομα.';
        }
        $saved = (array) (Settings::get('license.plans') ?? []);
        if (!isset($saved[$name]) && count($saved) >= 20) {
            return 'Έως 20 πακέτα.';
        }
        $saved[$name] = LicenseIssuer::moduleList($mods);
        Settings::set('license.plans', $saved);
        return null;
    }

    public static function deletePlan(string $name): void
    {
        $saved = (array) (Settings::get('license.plans') ?? []);
        unset($saved[$name]);
        Settings::set('license.plans', $saved);
    }

    // ---------- Ιστορικό ----------

    /** Εκδόσεις για μια εταιρεία (νεότερες πρώτα). */
    public static function tenantHistory(int $tenant): array
    {
        $rows = Tenant::unguarded(static fn() => App::db()->all('SELECT * FROM license_log WHERE for_tenant = ? ORDER BY id DESC LIMIT 100', [$tenant]));
        return array_map([self::class, 'row'], $rows);
    }

    /** Μία εγγραφή του license_log σε μορφή ιστορικού. */
    public static function row(array $r): array
    {
        $p = self::payload((string) $r['lic_key']) ?? [];
        return ['id' => (int) $r['id'], 'at' => $r['at'], 'customer' => $r['customer'], 'users' => (int) $r['users'], 'terminals' => (int) $r['terminals'], 'named' => (int) $r['named'],
            'expires' => $r['expires'] ?: null, 'install' => $r['install'], 'by' => $r['by_user'], 'note' => $r['note'], 'key' => $r['lic_key'], 'issued' => substr((string) $r['at'], 0, 10),
            'modules' => isset($p['modules']) && is_array($p['modules']) ? array_values(array_map('strval', $p['modules'])) : null,
            'kind' => $r['kind'] ?? null, 'changes' => json_decode((string) ($r['changes'] ?? ''), true) ?: [], 'for_tenant' => $r['for_tenant'] !== null ? (int) $r['for_tenant'] : null,
            'ref' => self::ref((string) $r['lic_key'])];
    }

    /** Μια έκδοση από το ιστορικό, με το αναγνωριστικό της. */
    public static function find(string $ref): ?array
    {
        foreach (LicenseIssuer::history() as $h) {
            if (($h['ref'] ?? '') === $ref) {
                return $h;
            }
        }
        return null;
    }

    /** Στοιχεία έκδοσης ιστορικού σε μορφή σύγκρισης / φόρμας. */
    public static function asData(array $h): array
    {
        return ['users' => (int) $h['users'], 'terminals' => (int) $h['terminals'], 'named' => (int) $h['named'], 'expires' => $h['expires'] ?: null,
            'modules' => $h['modules'] ?? null, 'customer' => $h['customer'] ?? null, 'install' => $h['install'] ?? null];
    }

    /** Στοιχεία για τη φόρμα (τιμές input). */
    public static function formValues(array $d): array
    {
        return ['users' => (string) (int) $d['users'], 'terminals' => (string) (int) $d['terminals'], 'named' => (string) (int) $d['named'], 'expires' => (string) ($d['expires'] ?? ''),
            'modules_limit' => is_array($d['modules'] ?? null) ? '1' : '', 'modules' => is_array($d['modules'] ?? null) ? $d['modules'] : []];
    }

    // ---------- Συνολική εικόνα ----------

    /**
     * Modules ανά εταιρεία: on = ενεργό, off = στην άδεια αλλά κλειστό, nolic = εκτός άδειας.
     * @return array<int, array<string, string>>
     */
    public static function matrix(array $tenantIds): array
    {
        $out = [];
        foreach ($tenantIds as $id) {
            $out[(int) $id] = Tenant::as((int) $id, static function () {
                $m = [];
                foreach (array_keys(Modules::all()) as $c) {
                    $m[$c] = !Modules::licensed($c) ? 'nolic' : (Modules::on($c) ? 'on' : 'off');
                }
                return $m;
            });
        }
        return $out;
    }

    /** Για χρήση στα views: λίστα modules μιας άδειας σε κείμενο. */
    public static function modulesLabel(?array $mods): string
    {
        return LicenseIssuer::modulesText($mods);
    }
}
