<?php
declare(strict_types=1);

namespace Modules\Orderedit;

use App\Core\App;

/** Σελίδες του module «Επεξεργασία παραγγελιών». Views: «@orderedit/…» → modules/orderedit/views/. */
final class Controller
{
    // ---------------------------------------------------------------- επεξεργασία παραγγελίας

    public function edit(string $findoc, array $state = []): string
    {
        $o = Edits::order((int) $findoc) ?? abort(404, 'Η παραγγελία δεν βρέθηκε.');
        $lines = Edits::lines((int) $findoc);
        $acc = Fields::access($o);
        if (!array_filter($acc, static fn($a) => $a['level'] !== 'none')) {
            abort(403, 'Δεν έχετε πρόσβαση σε κανένα πεδίο παραγγελίας (Αλλαγές παραγγελιών → Ρυθμίσεις → Δικαιώματα).');
        }
        $variants = [];
        if ($acc['line_variant']['level'] !== 'none') {
            foreach ($lines as $l) {
                $variants[(int) $l['mtrlines']] = Edits::variants($l);
            }
        }
        if (!$state && ($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'GET' && is_array($_GET['fix'] ?? null)) {
            $state = self::fixState($o, $lines, $_GET['fix']);
        }
        return view('@orderedit/edit', $state + [
            'title' => 'Επεξεργασία · ' . ($o['fincode'] ?: $o['findoc']), 'nav' => 'orders', 'o' => $o, 'lines' => $lines, 'acc' => $acc, 'fields' => Fields::all(),
            'locked' => Edits::locked((int) $findoc), 'busy' => Edits::busy((int) $findoc), 'history' => Timeline::build($o, array_column($lines, null, 'mtrlines')),
            'variants' => $variants, 'carriers' => Fields::carriers(), 'back' => self::back(), 'in' => null, 'errors' => [], 'conflicts' => [], 'preview' => null, 'reason' => '',
        ]);
    }

    /** Προτεινόμενη διόρθωση (π.χ. από τον έλεγχο διεύθυνσης του AI): «Τι θα αλλάξει» με τις τρέχουσες τιμές ως αφετηρία· χρειάζεται επιβεβαίωση. */
    private static function fixState(array $o, array $lines, array $fix): array
    {
        $in = ['f' => [], 'base' => [], 'q' => [], 'qbase' => [], 'v' => [], 'vbase' => []];
        foreach (['ship_address', 'ship_zip', 'ship_city'] as $k) {
            if (isset($fix[$k]) && is_scalar($fix[$k]) && trim((string) $fix[$k]) !== '' && ($f = Fields::get($k))) {
                $in['f'][$k] = mb_substr(trim((string) $fix[$k]), 0, 250);
                $in['base'][$k] = Fields::value($f, $o);
            }
        }
        $reason = 'Διόρθωση διεύθυνσης από τον έλεγχο AI';
        $d = Edits::diff($o, $lines, $in);
        if ($d['errors'] || $d['conflicts']) {
            return ['in' => $in, 'errors' => $d['errors'], 'conflicts' => $d['conflicts'], 'reason' => $reason];
        }
        if (!$d['items']) {
            flash('info', 'Η διεύθυνση είναι ήδη όπως την πρότεινε το AI.');
            return [];
        }
        return ['in' => $in, 'preview' => $d['items'], 'reason' => $reason, 'fromAi' => true];
    }

    /** Επιστροφή στη σελίδα από την οποία ήρθε ο χρήστης (μόνο εσωτερική διαδρομή). */
    private static function back(): string
    {
        $b = (string) input('back', '');
        return preg_match('~^/[a-z0-9/_\-?=&#.%]*$~i', $b) && !str_starts_with($b, '//') ? $b : '/orders';
    }

    /** Τα πεδία της φόρμας ως έχουν (για διόρθωση / επιβεβαίωση). */
    private static function formInput(): array
    {
        $arr = static fn(string $k) => is_array($_POST[$k] ?? null) ? array_map(static fn($v) => is_scalar($v) ? (string) $v : '', $_POST[$k]) : [];
        return ['f' => $arr('f'), 'base' => $arr('base'), 'q' => $arr('q'), 'qbase' => $arr('qbase'), 'v' => $arr('v'), 'vbase' => $arr('vbase')];
    }

    public function save(string $findoc): string
    {
        $o = Edits::order((int) $findoc) ?? abort(404, 'Η παραγγελία δεν βρέθηκε.');
        $lines = Edits::lines((int) $findoc);
        $in = self::formInput();
        $reason = mb_substr(trim((string) input('reason', '')), 0, 250);
        $d = Edits::diff($o, $lines, $in);
        $back = self::back();
        $self = '/orders/' . (int) $findoc . '/edit?back=' . rawurlencode($back);
        if ($d['errors'] || $d['conflicts']) {
            http_response_code(422);
            return $this->edit($findoc, ['in' => $in, 'errors' => $d['errors'], 'conflicts' => $d['conflicts'], 'reason' => $reason]);
        }
        if (!$d['items']) {
            flash('info', 'Δεν άλλαξε κανένα πεδίο.');
            redirect($self);
        }
        if ($d['reason_needed'] && $reason === '') {
            http_response_code(422);
            return $this->edit($findoc, ['in' => $in, 'errors' => ['_reason' => 'Γράψτε αιτία: κάποιο από τα πεδία που αλλάξατε τη ζητά.'], 'reason' => $reason]);
        }
        if (input('step') !== 'confirm') {
            return $this->edit($findoc, ['in' => $in, 'preview' => $d['items'], 'reason' => $reason]);
        }
        try {
            $r = Edits::submit($o, $d['items'], $reason);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
            redirect($self);
        }
        $no = $o['fincode'] ?: $o['findoc'];
        match (true) {
            $r['status'] === 'approval' => flash('success', "Η αλλαγή της $no στάλθηκε για έγκριση."),
            $r['status'] === 'local' => flash('success', "Η $no ενημερώθηκε τοπικά (χωρίς αποστολή στο SoftOne)."),
            !$r['ok'] && $r['local'] => flash('warning', "Το SoftOne δεν δέχτηκε την αλλαγή της $no (" . $r['error'] . '). Η εφαρμογή ενημερώθηκε τοπικά· η αποστολή μένει για επίλυση στην οθόνη SoftOne.'),
            $r['ok'] => flash('success', "Η $no ενημερώθηκε και στο SoftOne."),
            $r['status'] === 'uncertain' => flash('error', "Το SoftOne δεν απάντησε για την $no. Ελέγξτε στο SoftOne αν πέρασε η αλλαγή και επιλύστε την από την οθόνη SoftOne (δεν ξαναστέλνεται αυτόματα)."),
            $r['status'] === 'conflict' => flash('error', (string) $r['error']),
            default => flash('error', "Το SoftOne δεν δέχτηκε την αλλαγή της $no: " . $r['error'] . ' — η παραγγελία έμεινε όπως ήταν.'),
        };
        redirect($self);
    }

    /** Παλμός της σελίδας επεξεργασίας: ποιοι άλλοι έχουν ανοιχτή την παραγγελία (εκτέλεση ή επεξεργασία). */
    public function presence(string $findoc): never
    {
        if (input('leave')) {
            \App\Services\ExecPresence::leave();
            json_out(['ok' => true]);
        }
        json_out(['ok' => true, 'users' => \App\Services\ExecPresence::pulseOrder((int) $findoc)]);
    }

    // ---------------------------------------------------------------- λίστα, έγκριση

    public function index(): string
    {
        if (!can('orderedit.use') && !can('orderedit.approve') && !can('orderedit.manage')) {
            abort(403);
        }
        $tab = in_array(input('tab'), ['pending', 'all', 'attention'], true) ? (string) input('tab') : (can('orderedit.approve') && Edits::pendingCount() ? 'pending' : 'all');
        $q = mb_substr(trim((string) input('q', '')), 0, 60);
        $where = match ($tab) {
            'pending' => ['status' => ['approval', 'conflict']],
            'attention' => ['status' => ['failed', 'uncertain', 'sending']],
            default => [],
        };
        if (!can('orderedit.approve') && !can('orderedit.manage')) {
            $mine = true;   // απλός χρήστης: βλέπει τις δικές του αλλαγές και όλο το ιστορικό ανά παραγγελία
        }
        $rows = Edits::list($where + ['q' => $q], 300);
        if (!empty($mine)) {
            $rows = array_values(array_filter($rows, static fn($r) => (int) $r['user_id'] === (int) \App\Core\Auth::id()));
        }
        $db = App::db();
        return view('@orderedit/index', ['title' => 'Αλλαγές παραγγελιών', 'nav' => 'orderedit', 'tab' => $tab, 'q' => $q, 'rows' => $rows,
            'counts' => ['pending' => Edits::pendingCount(), 'attention' => (int) $db->value("SELECT COUNT(*) FROM oe_requests WHERE tenant_id = {T} AND status IN ('failed', 'uncertain', 'sending')")],
            'mine' => !empty($mine)]);
    }

    private function decide(string $id, string $what): never
    {
        $note = (string) input('note', '');
        $back = self::back();
        try {
            if ($what === 'approve') {
                $r = Edits::approve((int) $id, $note);
                flash($r['ok'] ? 'success' : 'error', $r['ok'] ? 'Εγκρίθηκε και πέρασε στο SoftOne.' : 'Εγκρίθηκε, αλλά: ' . ($r['error'] ?? 'σφάλμα'));
            } elseif ($what === 'reject') {
                Edits::reject((int) $id, $note);
                flash('success', 'Η αλλαγή απορρίφθηκε.');
            } else {
                Edits::cancel((int) $id);
                flash('success', 'Η αλλαγή ακυρώθηκε.');
            }
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect($back === '/orders' ? '/m/orderedit' : $back);
    }

    public function approve(string $id): never
    {
        $this->decide($id, 'approve');
    }

    public function reject(string $id): never
    {
        $this->decide($id, 'reject');
    }

    public function cancel(string $id): never
    {
        $this->decide($id, 'cancel');
    }

    // ---------------------------------------------------------------- μαζική αλλαγή

    public function bulk(): string
    {
        $last = $_SESSION['oe_bulk'] ?? null;
        if (!is_array($last) || ($last['tenant'] ?? null) !== \App\Core\Tenant::id() || !input('done')) {
            $last = null;
        }
        return view('@orderedit/bulk', ['title' => 'Μαζική αλλαγή παραγγελιών', 'nav' => 'orderedit', 'fields' => Edits::bulkFields(), 'carriers' => Fields::carriers(),
            'field' => '', 'value' => '', 'text' => '', 'reason' => '', 'rows' => null, 'last' => $last, 'max' => Edits::BULK_MAX]);
    }

    public function bulkRun(): string
    {
        $field = (string) input('field', '');
        $value = (string) input('value', '');
        $text = (string) input('codes', '');
        $reason = mb_substr(trim((string) input('reason', '')), 0, 250);
        $tokens = \App\Services\BulkUnbatch::parse($text);
        $data = ['title' => 'Μαζική αλλαγή παραγγελιών', 'nav' => 'orderedit', 'fields' => Edits::bulkFields(), 'carriers' => Fields::carriers(),
            'field' => $field, 'value' => $value, 'text' => $text, 'reason' => $reason, 'rows' => null, 'last' => null, 'max' => Edits::BULK_MAX];
        try {
            if (!$tokens) {
                throw new \RuntimeException('Γράψτε τουλάχιστον έναν αριθμό παραγγελίας.');
            }
            if (input('step') === 'run') {
                $r = Edits::bulkRun($field, $value, $tokens, $reason);
                $_SESSION['oe_bulk'] = ['tenant' => \App\Core\Tenant::id(), 'rows' => $r['rows'], 'field' => $field, 'label' => Fields::get($field)['label'] ?? $field,
                    'value' => $value, 'reason' => $reason, 'at' => now(), 'bulk' => $r['bulk']];
                $ok = count(array_filter($r['rows'], static fn($x) => $x['ok']));
                flash($ok ? 'success' : 'error', $ok ? "Καταχωρήθηκαν $ok αλλαγές." : 'Δεν έγινε καμία αλλαγή.');
                redirect('/m/orderedit/bulk?done=1');
            }
            $data['rows'] = Edits::bulkCheck($field, $value, $tokens);
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        return view('@orderedit/bulk', $data);
    }

    // ---------------------------------------------------------------- ρυθμίσεις

    public function setup(): string
    {
        $db = App::db();
        $roles = $db->all('SELECT code, label, perms FROM roles WHERE tenant_id = {T} ORDER BY code = \'admin\' DESC, label');
        foreach ($roles as &$r) {
            $p = (array) (json_decode((string) $r['perms'], true) ?: []);
            $r['can_use'] = in_array('*', $p, true) || in_array('orderedit.use', $p, true);
        }
        unset($r);
        return view('@orderedit/setup', ['title' => 'Αλλαγές παραγγελιών · Ρυθμίσεις', 'nav' => 'orderedit', 'fields' => Fields::all(), 'cfg' => Fields::config(),
            'matrix' => Fields::roleMatrix(), 'roles' => $roles, 'users' => $db->all('SELECT id, name, username, role FROM users WHERE tenant_id = {T} AND active = 1 ORDER BY name'),
            'tab' => in_array(input('tab'), ['fields', 'perms', 'users', 'erp'], true) ? (string) input('tab') : 'fields', 'custom' => Fields::custom()]);
    }

    public function saveSetup(): never
    {
        $cfg = Fields::config();
        $tab = in_array(input('tab'), ['fields', 'perms', 'users', 'erp'], true) ? (string) input('tab') : 'fields';
        $post = static fn(string $k): array => is_array($_POST[$k] ?? null) ? $_POST[$k] : [];
        try {
            if ($tab === 'fields') {
                [$cfg['fields'], $cfg['custom']] = self::parseFields($post('fd'), $post('cf'), $post('nf'));
            } elseif ($tab === 'perms') {
                $roles = [];
                foreach ($post('m') as $role => $row) {
                    foreach ((array) $row as $k => $l) {
                        $roles[(string) $role][(string) $k] = isset(Fields::LEVELS[$l]) ? (string) $l : 'none';
                    }
                }
                $cfg['roles'] = $roles;
            } elseif ($tab === 'users') {
                $users = [];
                $valid = array_flip(App::db()->column('SELECT id FROM users WHERE tenant_id = {T}'));
                foreach ($post('u') as $row) {
                    $uid = (int) ($row['user'] ?? 0);
                    $k = (string) ($row['field'] ?? '');
                    $l = (string) ($row['level'] ?? '');
                    if (!empty($row['del']) || !isset($valid[$uid]) || !Fields::get($k) || !isset(Fields::LEVELS[$l])) {
                        continue;
                    }
                    $users[(string) $uid][$k] = $l;
                }
                $cfg['users'] = $users;
            } else {
                $obj = strtoupper(trim((string) input('object', 'SALDOC')));
                if (!preg_match('/^[A-Z][A-Z0-9_]{1,30}$/', $obj)) {
                    throw new \RuntimeException('Το αντικείμενο SoftOne γράφεται με κεφαλαία λατινικά, π.χ. SALDOC.');
                }
                $cfg['object'] = $obj;
                $cfg['self_approve'] = (bool) input('self_approve');
                $cfg['local'] = isset(Fields::LOCAL[(string) input('local')]) ? (string) input('local') : 'erp';
            }
            Fields::save($cfg);
            flash('success', 'Οι ρυθμίσεις αποθηκεύτηκαν.');
        } catch (\RuntimeException $e) {
            flash('error', $e->getMessage());
        }
        redirect('/m/orderedit/setup?tab=' . $tab);
    }

    /** Πεδία από τη φόρμα: ρυθμίσεις ενσωματωμένων, custom (υπάρχοντα + νέο). @return array{0:array, 1:array} */
    private static function parseFields(array $fd, array $cf, array $nf): array
    {
        $states = static fn($v) => array_values(array_intersect(array_keys(Fields::STATES), array_keys(array_filter((array) $v))));
        $path = static function (mixed $v, string $label): string {
            $p = strtoupper(trim((string) $v));
            if ($p !== '' && !preg_match('/^[A-Z][A-Z0-9_]*\.[A-Z][A-Z0-9_]*$/', $p) && !preg_match('/^ITELINES\.[A-Z0-9_]+$/', $p)) {
                throw new \RuntimeException("$label: το πεδίο SoftOne γράφεται ΑΝΤΙΚΕΙΜΕΝΟ.ΠΕΔΙΟ, π.χ. MTRDOC.SHIPPINGADDR.");
            }
            return $p;
        };
        $pattern = static function (mixed $v, string $label): string {
            $p = trim((string) $v);
            if ($p !== '' && @preg_match('~' . str_replace('~', '\~', $p) . '~u', '') === false) {
                throw new \RuntimeException("$label: μη έγκυρη μορφή (regular expression).");
            }
            return mb_substr($p, 0, 200);
        };
        $fields = [];
        foreach (Fields::BUILTIN as $k => $d) {
            $r = (array) ($fd[$k] ?? []);
            $label = mb_substr(trim((string) ($r['label'] ?? '')), 0, 60) ?: $d['label'];
            $fields[$k] = ['on' => !empty($r['on']), 'label' => $label, 'path' => $d['type'] === 'line' ? $d['path'] : $path($r['path'] ?? '', $label),
                'states' => $states($r['states'] ?? []), 'req' => !empty($r['req']), 'reason' => !empty($r['reason'])];
            if ($d['type'] !== 'line') {
                $fields[$k]['max'] = max(1, min(4000, (int) ($r['max'] ?? $d['max'])));
                $fields[$k] += ['pattern' => $pattern($r['pattern'] ?? '', $label), 'hint' => mb_substr(trim((string) ($r['hint'] ?? '')), 0, 120)];
            }
        }
        $custom = [];
        $rows = $cf;
        if (trim((string) ($nf['label'] ?? '')) !== '') {
            $slug = strtolower(trim((string) ($nf['key'] ?? '')));
            if ($slug === '') {
                $slug = strtolower(preg_replace('/[^A-Za-z0-9]+/', '_', self::latin((string) $nf['label'])) ?? '');
            }
            $slug = 'x_' . trim(preg_replace('/[^a-z0-9_]+/', '_', preg_replace('/^x_/', '', $slug)) ?? '', '_');
            if (!preg_match('/^x_[a-z0-9_]{1,30}$/', $slug)) {
                throw new \RuntimeException('Νέο πεδίο: ο κωδικός γράφεται με λατινικά, π.χ. delivery_time.');
            }
            if (isset($cf[$slug])) {
                throw new \RuntimeException("Υπάρχει ήδη πεδίο με κωδικό $slug.");
            }
            $rows[$slug] = $nf + ['on' => 1, 'states' => ['open' => 1, 'batched' => 1]];
        }
        foreach ($rows as $k => $r) {
            $r = (array) $r;
            if (!preg_match('/^x_[a-z0-9_]{1,30}$/', (string) $k) || !empty($r['del'])) {
                continue;
            }
            $label = mb_substr(trim((string) ($r['label'] ?? '')), 0, 60) ?: (string) $k;
            $type = isset(Fields::TYPES[$r['type'] ?? '']) ? (string) $r['type'] : 'text';
            $sync = trim((string) ($r['sync'] ?? ''));
            if ($sync !== '' && !preg_match('/^[A-Za-z_][A-Za-z0-9_.]{0,59}$/', $sync)) {
                throw new \RuntimeException("$label: το πεδίο συγχρονισμού γράφεται με λατινικά, π.χ. CCCDELIVERY.");
            }
            $opts = array_values(array_filter(array_map('trim', preg_split('/\R|;/u', (string) ($r['options'] ?? '')) ?: []), static fn($v) => $v !== ''));
            if ($type === 'select' && !$opts) {
                throw new \RuntimeException("$label: η λίστα επιλογών χρειάζεται τουλάχιστον μία επιλογή.");
            }
            $custom[(string) $k] = ['on' => !empty($r['on']), 'label' => $label, 'type' => $type, 'path' => $path($r['path'] ?? '', $label), 'sync' => $sync,
                'options' => array_slice($opts, 0, 100), 'states' => $states($r['states'] ?? []), 'req' => !empty($r['req']), 'reason' => !empty($r['reason']),
                'max' => max(1, min(4000, (int) ($r['max'] ?? 200))), 'min' => is_numeric($r['min'] ?? null) ? (float) $r['min'] : null, 'maxv' => is_numeric($r['maxv'] ?? null) ? (float) $r['maxv'] : null,
                'pattern' => $pattern($r['pattern'] ?? '', $label), 'hint' => mb_substr(trim((string) ($r['hint'] ?? '')), 0, 120), 'group' => 'Πρόσθετα'];
        }
        return [$fields, $custom];
    }

    /** Ελληνικά → λατινικά για αυτόματο κωδικό πεδίου. */
    private static function latin(string $s): string
    {
        $map = ['α' => 'a', 'β' => 'v', 'γ' => 'g', 'δ' => 'd', 'ε' => 'e', 'ζ' => 'z', 'η' => 'i', 'θ' => 'th', 'ι' => 'i', 'κ' => 'k', 'λ' => 'l', 'μ' => 'm', 'ν' => 'n', 'ξ' => 'x',
            'ο' => 'o', 'π' => 'p', 'ρ' => 'r', 'σ' => 's', 'ς' => 's', 'τ' => 't', 'υ' => 'y', 'φ' => 'f', 'χ' => 'ch', 'ψ' => 'ps', 'ω' => 'o',
            'ά' => 'a', 'έ' => 'e', 'ή' => 'i', 'ί' => 'i', 'ό' => 'o', 'ύ' => 'y', 'ώ' => 'o', 'ϊ' => 'i', 'ϋ' => 'y', 'ΐ' => 'i', 'ΰ' => 'y'];
        return mb_substr(strtr(mb_strtolower($s), $map), 0, 30);
    }
}
