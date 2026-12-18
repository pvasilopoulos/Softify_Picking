<?php
declare(strict_types=1);

namespace App\Controllers;

use App\Services\Setup;

/** Οδηγός εγκατάστασης (μόνο όσο δεν υπάρχει config/config.php). */
final class SetupController
{
    public const STEPS = ['token' => 'Κωδικός εγκατάστασης', 'db' => 'Έλεγχος & βάση', 'data' => 'Δεδομένα', 'admin' => 'Διαχειριστής', 'finish' => 'Ολοκλήρωση'];

    private function &state(): array
    {
        $_SESSION['setup'] ??= [];
        return $_SESSION['setup'];
    }

    private function step(array $s): string
    {
        $want = (string) ($_GET['step'] ?? '');
        $max = match (true) {
            empty($s['auth']) => 'token',
            empty($s['db']) => 'db',
            empty($s['mode']) => 'data',
            $s['mode'] === 'new' && empty($s['admin']) => 'admin',
            default => 'finish',
        };
        $order = array_keys(self::STEPS);
        // Επιστροφή σε προηγούμενο βήμα επιτρέπεται, όχι άλμα μπροστά
        if ($want !== '' && in_array($want, $order, true) && array_search($want, $order, true) <= array_search($max, $order, true) && !($want === 'admin' && ($s['mode'] ?? '') !== 'new')) {
            return $want === 'token' && !empty($s['auth']) ? 'db' : $want;
        }
        return $max;
    }

    public function show(array $msg = []): string
    {
        $s = &$this->state();
        $token = Setup::ensureToken();
        return view('setup/index', [
            'title' => 'Εγκατάσταση', 'step' => $this->step($s), 's' => $s, 'tokenOk' => $token !== null, 'msg' => $msg,
            'req' => Setup::requirements(), 'reqOk' => Setup::requirementsOk(), 'sqlite' => Setup::sqliteFiles(), 'appKey' => Setup::hasAppKey(),
            'host' => $_SERVER['HTTP_HOST'] ?? '',
        ], 'blank');
    }

    public function post(): string
    {
        $s = &$this->state();
        $a = (string) input('action', '');
        if ($a !== 'token' && empty($s['auth'])) {
            return $this->show(['error' => 'Δώστε πρώτα τον κωδικό εγκατάστασης.']);
        }
        try {
            switch ($a) {
                case 'token':
                    if (!Setup::checkToken((string) input('token', ''))) {
                        usleep(800000);
                        return $this->show(['error' => 'Λάθος κωδικός εγκατάστασης.']);
                    }
                    session_regenerate_id(true);
                    $s['auth'] = true;
                    break;
                case 'db':
                    if (!Setup::requirementsOk()) {
                        return $this->show(['error' => 'Λείπουν απαραίτητα στοιχεία του server (δείτε τη λίστα).']);
                    }
                    $m = ['host' => trim((string) input('host', 'localhost')) ?: 'localhost', 'port' => (int) input('port', 3306) ?: 3306,
                        'database' => trim((string) input('database', '')), 'username' => trim((string) input('username', '')),
                        'password' => (string) input('password', '') !== '' ? (string) input('password') : (string) ($s['db']['password'] ?? '')];
                    if ($m['database'] === '' || $m['username'] === '') {
                        return $this->show(['error' => 'Συμπληρώστε όνομα βάσης και χρήστη.', 'old' => $m]);
                    }
                    $t = Setup::testDb($m);
                    if (!$t['ok']) {
                        return $this->show(['error' => $t['error'], 'old' => $m]);
                    }
                    if (!empty($t['foreign'])) {
                        return $this->show(['error' => 'Η βάση έχει πίνακες άλλης εφαρμογής· χρησιμοποιήστε άδεια βάση μόνο για το Softify Picking.', 'old' => $m]);
                    }
                    $s['db'] = $m;
                    $s['dbinfo'] = $t;
                    unset($s['mode']);
                    break;
                case 'data':
                    $mode = (string) input('mode', '');
                    $info = $s['dbinfo'] ?? [];
                    if ($mode === 'existing' && empty($info['users'])) {
                        return $this->show(['error' => 'Η βάση δεν έχει δεδομένα Softify Picking· εισαγάγετε πρώτα το dump στο Plesk ή επιλέξτε άλλο τρόπο.']);
                    }
                    if ($mode === 'new' && !empty($info['rows'])) {
                        return $this->show(['error' => 'Η βάση έχει ήδη δεδομένα· επιλέξτε «Υπάρχοντα δεδομένα» ή χρησιμοποιήστε άδεια βάση.']);
                    }
                    if ($mode === 'sqlite') {
                        $f = basename((string) input('sqlite', ''));
                        if (!in_array($f, array_column(Setup::sqliteFiles(), 'name'), true)) {
                            return $this->show(['error' => 'Επιλέξτε αρχείο SQLite από το storage/.']);
                        }
                        if (!empty($info['rows'])) {
                            return $this->show(['error' => 'Η εισαγωγή από SQLite γίνεται μόνο σε άδεια βάση.']);
                        }
                        $s['sqlite'] = $f;
                    }
                    if (!in_array($mode, ['new', 'existing', 'sqlite'], true)) {
                        return $this->show(['error' => 'Επιλέξτε τρόπο.']);
                    }
                    $s['mode'] = $mode;
                    unset($s['admin']);
                    break;
                case 'admin':
                    $adm = ['company' => trim((string) input('company', '')), 'username' => strtolower(trim((string) input('username', ''))),
                        'name' => trim((string) input('name', '')), 'password' => (string) input('password', ''), 'pin' => trim((string) input('pin', ''))];
                    $err = match (true) {
                        !preg_match('/^[a-z0-9._-]{3,40}$/', $adm['username']) => 'Όνομα χρήστη: 3–40 λατινικοί χαρακτήρες, αριθμοί, . _ -',
                        $adm['name'] === '' => 'Συμπληρώστε ονοματεπώνυμο.',
                        mb_strlen($adm['password']) < 10 || !preg_match('/\pL/u', $adm['password']) || !preg_match('/\d/', $adm['password']) => 'Κωδικός: τουλάχιστον 10 χαρακτήρες με γράμματα και αριθμούς.',
                        $adm['password'] !== (string) input('password2', '') => 'Οι κωδικοί δεν ταιριάζουν.',
                        $adm['pin'] !== '' && !preg_match('/^\d{4,8}$/', $adm['pin']) => 'PIN: 4–8 ψηφία (ή κενό).',
                        default => null,
                    };
                    if ($err) {
                        return $this->show(['error' => $err, 'old' => $adm]);
                    }
                    $s['admin'] = $adm;
                    break;
                case 'install':
                    $r = Setup::install(['db' => $s['db'], 'mode' => $s['mode'], 'sqlite' => $s['sqlite'] ?? null, 'admin' => $s['admin'] ?? null,
                        'company' => $s['admin']['company'] ?? '', 'timezone' => (string) input('timezone', 'Europe/Athens')]);
                    $mode = $s['mode'];
                    unset($_SESSION['setup']);
                    session_regenerate_id(true);
                    return view('setup/done', ['title' => 'Η εγκατάσταση ολοκληρώθηκε', 'r' => $r, 'mode' => $mode], 'blank');
                default:
                    return $this->show();
            }
        } catch (\Throwable $e) {
            error_log('setup: ' . $e);
            return $this->show(['error' => $e->getMessage()]);
        }
        redirect('/setup');
    }
}
