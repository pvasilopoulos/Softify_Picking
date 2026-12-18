<?php
declare(strict_types=1);

namespace App\Services;

use App\Core\App;

/**
 * Συντομεύσεις πληκτρολογίου (Ρυθμίσεις → Συντομεύσεις): πλήκτρο ανά ενέργεια και κανόνες λειτουργίας.
 * Μορφή πλήκτρου: «[Ctrl+][Alt+][Shift+]Πλήκτρο», π.χ. V, Shift+V, Ctrl+Enter, F2, ArrowDown, Space.
 * Τα γράμματα ταιριάζουν με τη φυσική θέση (e.code), ώστε να δουλεύουν και με ελληνικό πληκτρολόγιο.
 */
final class Shortcuts
{
    /** ομάδα => [ενέργεια => [ετικέτα, προεπιλογή]] */
    public const ACTIONS = [
        'Εκτέλεση παραγγελιών' => [
            'run'     => ['Εκτέλεση παραγγελίας', 'Enter'],
            'next'    => ['Επόμενη παραγγελία', 'ArrowDown'],
            'prev'    => ['Προηγούμενη παραγγελία', 'ArrowUp'],
            'voucher' => ['Έκδοση voucher', 'V'],
            'cancelv' => ['Ακύρωση voucher', ''],
            'label'   => ['Εκτύπωση ετικέτας voucher', 'L'],
            'slip'    => ['Εκτύπωση δελτίου', 'D'],
            'softone' => ['Αποστολή στο SoftOne', 'S'],
            'doc'     => ['Απόδειξη SoftOne', 'R'],
            'check'   => ['Πεδίο ελέγχου με scan', 'F2'],
            'unbatch' => ['Αποδέσμευση παραγγελίας', ''],
            'tab_todo' => ['Φίλτρο «Εκκρεμούν»', ''],
            'tab_all' => ['Φίλτρο «Όλες»', ''],
        ],
        'Λίστα παραγγελιών' => [
            'ord_next'   => ['Επόμενη παραγγελία στη λίστα', 'J'],
            'ord_prev'   => ['Προηγούμενη παραγγελία στη λίστα', 'K'],
            'ord_open'   => ['Άνοιγμα λεπτομερειών', 'O'],
            'ord_select' => ['Επιλογή / αποεπιλογή για batch', 'X'],
            'ord_full'   => ['Επιλογή όλων των πλήρως διαθέσιμων', ''],
            'ord_batch'  => ['Δημιουργία batch από την επιλογή', ''],
        ],
        'Picking (σάρωση)' => [
            'pick_skip'   => ['Παράλειψη στάσης', 'F4'],
            'pick_manual' => ['+1 χωρίς scan', 'F6'],
            'pick_undo'   => ['Αναίρεση τελευταίας σάρωσης', 'F8'],
            'pick_short'  => ['Δήλωση έλλειψης', 'F9'],
        ],
        'Γενικά (όλες οι σελίδες)' => [
            'search'  => ['Αναζήτηση στη σελίδα', '/'],
            'go_dashboard' => ['Μετάβαση: Dashboard', ''],
            'go_orders' => ['Μετάβαση: Παραγγελίες', ''],
            'go_picking' => ['Μετάβαση: Picking', ''],
            'go_execute' => ['Μετάβαση: Εκτέλεση', ''],
            'help'    => ['Λίστα συντομεύσεων', '?'],
        ],
    ];

    public const RULES = [
        'enabled'        => ['Ενεργές συντομεύσεις', 'Απενεργοποίηση όλων των πλήκτρων συντόμευσης της εφαρμογής.', true],
        'hints'          => ['Ενδείξεις πλήκτρων στα κουμπιά', 'Εμφανίζονται τα πλήκτρα (π.χ. «V») δίπλα σε κουμπιά και στη γραμμή βοήθειας.', true],
        'fkeys_in_input' => ['Τα F-πλήκτρα λειτουργούν και μέσα σε πεδία', 'π.χ. F2 / F8 ενώ ο κέρσορας είναι στο πεδίο scan. Τα υπόλοιπα πλήκτρα αγνοούνται όσο γράφετε.', true],
        'scanner_guard'  => ['Προστασία από barcode scanner', 'Πλήκτρα που έρχονται πολύ γρήγορα (ριπή scanner) δεν εκτελούν ενέργειες εκτός πεδίου.', true],
        'confirm_softone' => ['Επιβεβαίωση πριν την αποστολή στο SoftOne', 'Ερώτηση όταν η αποστολή γίνεται από το πληκτρολόγιο.', false],
        'confirm_run'    => ['Επιβεβαίωση πριν την Εκτέλεση', 'Ερώτηση όταν η Εκτέλεση γίνεται από το πληκτρολόγιο.', false],
        'auto_next'      => ['Μετά την εκτέλεση, πλήκτρο Εκτέλεσης = επόμενη', 'Σε ολοκληρωμένη παραγγελία το πλήκτρο Εκτέλεσης πηγαίνει στην επόμενη.', true],
    ];

    public static function defaults(): array
    {
        $d = [];
        foreach (self::ACTIONS as $acts) {
            foreach ($acts as $k => [, $def]) {
                $d[$k] = $def;
            }
        }
        return $d;
    }

    /** @return array{keys:array<string,string>, rules:array<string,bool>} */
    public static function config(): array
    {
        $c = (array) (App::config('app.shortcuts') ?? []);
        $keys = self::defaults();
        foreach ((array) ($c['keys'] ?? []) as $k => $v) {
            if (array_key_exists($k, $keys)) {
                $keys[$k] = self::normalize((string) $v);
            }
        }
        $rules = [];
        foreach (self::RULES as $k => [, , $def]) {
            $rules[$k] = array_key_exists($k, (array) ($c['rules'] ?? [])) ? (bool) $c['rules'][$k] : $def;
        }
        return ['keys' => $keys, 'rules' => $rules];
    }

    public static function fromInput(array $in): array
    {
        $keys = [];
        foreach (self::defaults() as $k => $def) {
            $keys[$k] = self::normalize((string) ($in['keys'][$k] ?? $def));
        }
        $rules = [];
        foreach (array_keys(self::RULES) as $k) {
            $rules[$k] = !empty($in['rules'][$k]);
        }
        return ['keys' => $keys, 'rules' => $rules];
    }

    /** Κανονική μορφή: Ctrl+Alt+Shift+Πλήκτρο (γράμματα κεφαλαία). */
    public static function normalize(string $combo): string
    {
        $combo = trim($combo);
        if ($combo === '') {
            return '';
        }
        $parts = preg_split('/\s*\+\s*(?=.)/u', $combo) ?: [];
        $key = (string) array_pop($parts);
        $mods = array_map(static fn($m) => ucfirst(strtolower($m)), $parts);
        $order = array_values(array_intersect(['Ctrl', 'Alt', 'Shift'], $mods));
        $key = mb_strlen($key) === 1 ? mb_strtoupper($key) : (preg_match('/^f\d{1,2}$/i', $key) ? strtoupper($key) : ucfirst($key));
        return mb_substr(implode('+', array_merge($order, [$key])), 0, 30);
    }

    /** Διπλοεγγραφές: πλήκτρο => ενέργειες (για προειδοποίηση). */
    public static function conflicts(array $keys): array
    {
        $by = [];
        foreach ($keys as $a => $k) {
            if ($k !== '') {
                $by[$k][] = $a;
            }
        }
        return array_filter($by, static fn($a) => count($a) > 1);
    }

    /** Για τη σελίδα: κλειδιά + κανόνες + ετικέτες (λίστα βοήθειας). */
    public static function client(): array
    {
        $c = self::config();
        $labels = [];
        foreach (self::ACTIONS as $acts) {
            foreach ($acts as $k => [$l]) {
                $labels[$k] = $l;
            }
        }
        return $c + ['labels' => $labels];
    }
}
