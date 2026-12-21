<?php
declare(strict_types=1);

/** Tests: module «Επεξεργασία παραγγελιών» (πεδία, δικαιώματα, συγκρούσεις, έγκριση, SoftOne, γραμμές, μαζική αλλαγή, σελίδες). Φορτώνεται από το tests/run.php. */

use App\Core\App;
use App\Core\Auth;
use App\Core\Modules;
use App\Core\Settings;
use App\Soft1\Soft1Exception;
use Modules\Orderedit\Edits;
use Modules\Orderedit\Fields;

echo "▶ Επεξεργασία παραγγελιών\n";
$od = App::db();
$oeUser = static function (string $username) use ($od): void {
    $_SESSION['uid'] = (int) $od->value('SELECT id FROM users WHERE tenant_id = {T} AND username = ?', [$username]);
    (new ReflectionClass(Auth::class))->setStaticPropertyValue('user', null);
};
$oeUser('admin');
$modsBefore = Settings::get('modules');
Modules::saveFrom(['mod' => array_fill_keys(array_keys(Modules::all()), 1)]);
Modules::flush();
check('Module: υπάρχει, ενεργοποιείται, πίνακες με φίλτρο εταιρείας', Modules::on('orderedit') && in_array('oe_requests', Modules::tables(), true)
    && (int) $od->value('SELECT COUNT(*) FROM oe_requests WHERE tenant_id = {T}') >= 0);

// Packer με δικαίωμα επεξεργασίας (ο πίνακας πεδίων ορίζει τι αλλάζει)
$packRole = $od->one("SELECT perms FROM roles WHERE tenant_id = {T} AND code = 'packer'");
$od->run("UPDATE roles SET perms = ? WHERE tenant_id = {T} AND code = 'packer'", [json_encode(array_merge(json_decode((string) $packRole['perms'], true) ?: [], ['orderedit.use']))]);
Auth::resetRoles();
Settings::set('orderedit', null);
Settings::set('sync.extra_keys', null);
Fields::reset();

// Ψεύτικο SoftOne: καταγράφει τα αιτήματα, αποτυγχάνει κατά παραγγελία
$oeFake = new class implements \App\Soft1\Client {
    public array $calls = [];
    public ?string $fail = null;   // null · 'fail' · 'uncertain'
    public function pendingOrders(): array { return []; }
    public function purchaseOrders(?int $findoc = null): array { return []; }
    public function setData(string $object, array $data, ?string $key = null): array
    {
        $this->calls[] = ['object' => $object, 'data' => $data, 'key' => $key];
        if ($this->fail) {
            throw new Soft1Exception($this->fail === 'uncertain' ? 'Λήξη χρόνου' : 'Λάθος πεδίο', $this->fail === 'uncertain');
        }
        return ['id' => (string) $key, 'fincode' => ''];
    }
    public function printDoc(string $object, string $key): string { return ''; }
    public function stock(): ?array { return null; }
    public function itemImage(int $mtrl): ?string { return null; }
    public function hasImages(): bool { return false; }
    public function test(): array { return ['ok' => true]; }
    public function series(string $object, ?int $sosource): array { return []; }
    public function mode(): string { return 'live'; }
    public function api(): string { return 'custom'; }
};
(new ReflectionProperty(App::class, 'soft1'))->setValue(null, $oeFake);

// Δοκιμαστικές παραγγελίες: Ο1 εκκρεμής με 2 γραμμές, Ο2 με voucher, Ο3 εκκρεμής με άλλο μέγεθος του είδους της Ο1
[$o1, $o2, $o3] = [870001, 870002, 870003];
$od->insert('orders', ['findoc' => $o1, 'fincode' => 'OE-1', 'customer_name' => 'Μαρία Π.', 'phone' => '6900000001', 'ship_address' => 'Ερμού 1', 'ship_zip' => '10563', 'ship_city' => 'Αθήνα',
    'courier_code' => '7', 'courier_name' => 'ACS', 'comments' => 'Αρχικό σχόλιο', 'cod_amount' => 20, 'status' => 'open', 'synced_at' => now(), 'seen_at' => now(), 'sync_hash' => 'h1']);
$od->insert('orders', ['findoc' => $o2, 'fincode' => 'OE-2', 'customer_name' => 'Νίκος Κ.', 'phone' => '6900000002', 'ship_address' => 'Σταδίου 2', 'courier_code' => 'S:4', 'courier_name' => 'Παραλαβή από κατάστημα',
    'status' => 'batched', 'voucher' => 'V123', 'packed_at' => now(), 'synced_at' => now(), 'seen_at' => now()]);
$od->insert('orders', ['findoc' => $o3, 'fincode' => 'OE-3', 'customer_name' => 'Γιώργος Λ.', 'ship_address' => 'Αιόλου 3', 'courier_code' => '7', 'courier_name' => 'ACS', 'status' => 'open', 'synced_at' => now(), 'seen_at' => now()]);
$od->insert('order_lines', ['findoc' => $o1, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 770011, 'erp_mtrl' => 7700, 'dim1' => 1, 'item_code' => 'OESKU-M', 'item_name' => 'Φόρεμα', 'color' => 'Μαύρο', 'size' => 'M', 'qty_ordered' => 2, 'qty_open' => 2, 'price' => 30, 'lineval' => 60]);
$od->insert('order_lines', ['findoc' => $o1, 'mtrlines' => 2, 'linenum' => 2, 'mtrl' => 770021, 'erp_mtrl' => 7701, 'item_code' => 'OESKU-B', 'item_name' => 'Τσάντα', 'qty_ordered' => 1, 'qty_open' => 1, 'price' => 50, 'lineval' => 50]);
$od->insert('order_lines', ['findoc' => $o3, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 770012, 'erp_mtrl' => 7700, 'dim1' => 2, 'item_code' => 'OESKU-L', 'item_name' => 'Φόρεμα', 'color' => 'Μαύρο', 'size' => 'L', 'qty_ordered' => 1, 'qty_open' => 1]);
$od->insert('order_lines', ['findoc' => $o2, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 770021, 'erp_mtrl' => 7701, 'item_code' => 'OESKU-B', 'qty_ordered' => 1, 'qty_open' => 1]);
$ord = static fn(int $f) => Edits::order($f);
$form = static function (int $f, array $changes, array $base = []) use ($ord): array {
    $o = $ord($f);
    $in = ['f' => [], 'base' => [], 'q' => [], 'qbase' => [], 'v' => [], 'vbase' => []];
    foreach ($changes as $k => $v) {
        if (str_starts_with($k, 'q:')) {
            $in['q'][substr($k, 2)] = (string) $v;
        } elseif (str_starts_with($k, 'v:')) {
            $in['v'][substr($k, 2)] = (string) $v;
        } else {
            $in['f'][$k] = (string) $v;
            $in['base'][$k] = $base[$k] ?? Fields::value(Fields::get($k), $o);
        }
    }
    return $in;
};

// ---------- Πεδία, δικαιώματα, κανόνες
$all = Fields::all();
check('Πεδία: κεφαλίδα και γραμμές, με πεδίο SoftOne στα βασικά', isset($all['phone'], $all['ship_address'], $all['courier'], $all['line_qty'], $all['line_variant'])
    && $all['ship_address']['path'] === 'MTRDOC.SHIPPINGADDR' && $all['line_qty']['line']);
$admin = Auth::user();
$packer = $od->one("SELECT * FROM users WHERE tenant_id = {T} AND username = 'packer1'");
$picker = $od->one("SELECT * FROM users WHERE tenant_id = {T} AND username = 'picker1'");
check('Δικαιώματα: ο Διαχειριστής αλλάζει όλα', !array_filter(array_keys($all), static fn($k) => Fields::level($k, $admin) !== 'edit'));
check('Δικαιώματα: packer — τηλέφωνο αλλαγή, διεύθυνση με έγκριση, μεταφορέας προβολή (προεπιλογή)', Fields::level('phone', $packer) === 'edit'
    && Fields::level('ship_address', $packer) === 'approve' && Fields::level('courier', $packer) === 'view');
check('Δικαιώματα: picker μόνο προβολή', Fields::level('phone', $picker) === 'view' && Fields::level('comments', $picker) === 'view');
$cfg = Fields::config();
$cfg['users'] = [(string) $packer['id'] => ['courier' => 'edit']];
Fields::save($cfg);
check('Δικαιώματα: εξαίρεση χρήστη υπερισχύει του ρόλου', Fields::level('courier', $packer) === 'edit' && Fields::level('courier', $picker) === 'view');
$cfg['users'] = [];
Fields::save($cfg);
$acc2 = Fields::access($ord($o2), $admin);
check('Κανόνες: με voucher κλειδώνει διεύθυνση και μεταφορέας, όχι το τηλέφωνο', !$acc2['ship_address']['can'] && str_contains((string) $acc2['ship_address']['why'], 'voucher')
    && !$acc2['courier']['can'] && $acc2['phone']['can'] && !$acc2['line_qty']['can']);
$od->run("UPDATE orders SET status = 'executed' WHERE tenant_id = {T} AND findoc = ?", [$o2]);
check('Κανόνες: εκτελεσμένη → τίποτα', !array_filter(Fields::access($ord($o2), $admin), static fn($a) => $a['can']));
$od->run("UPDATE orders SET status = 'batched' WHERE tenant_id = {T} AND findoc = ?", [$o2]);
check('Έλεγχος τιμών: ΤΚ, email, τηλέφωνο, ποσό, υποχρεωτικό', Fields::validate($all['ship_zip'], '1056') !== null && Fields::validate($all['ship_zip'], '10563') === null
    && Fields::validate($all['email'], 'x@') !== null && Fields::validate($all['phone'], '+30 690 000 0001') === null && Fields::validate($all['cod_amount'], '-1') !== null
    && Fields::validate($all['ship_address'], '') !== null && Fields::clean($all['cod_amount'], '12,5') === '12.50' && Fields::clean($all['ship_zip'], '105 63') === '10563');

// ---------- Διαφορές και συγκρούσεις
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, []));
check('Διαφορές: χωρίς αλλαγές → τίποτα', !$d['items'] && !$d['errors'] && !$d['conflicts']);
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['phone' => '6911111111', 'ship_zip' => '123']));
check('Διαφορές: λάθος ΤΚ → σφάλμα, το σωστό πεδίο μετρά', count($d['items']) === 1 && isset($d['errors']['ship_zip']));
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['ship_city' => 'Πειραιάς'], ['ship_city' => 'Θεσσαλονίκη']));
check('Σύγκρουση: η τιμή άλλαξε από τότε που την είδε ο χρήστης → δεν γράφεται', !$d['items'] && count($d['conflicts']) === 1 && $d['conflicts'][0]['current'] === 'Αθήνα');

// ---------- Αποθήκευση με άμεση αποστολή
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['phone' => '6911111111', 'ship_address' => 'Ερμού 12', 'courier' => 'S:4']));
$r = Edits::submit($ord($o1), $d['items'], 'αλλαγή από πελάτη');
$call = end($oeFake->calls);
$o = $ord($o1);
check('Αποστολή: πέρασε στο SoftOne και εφαρμόστηκε', $r['ok'] && $r['status'] === 'done' && $o['phone'] === '6911111111' && $o['ship_address'] === 'Ερμού 12'
    && $o['courier_code'] === 'S:4' && $o['courier_name'] === 'Παραλαβή από κατάστημα' && $o['shipment_id'] === '4', json_encode($r, JSON_UNESCAPED_UNICODE));
check('Αποστολή: μόνο τα πεδία που άλλαξαν, ίδιο παραστατικό (KEY = FINDOC)', $call['key'] === (string) $o1 && $call['object'] === 'SALDOC'
    && $call['data']['MTRDOC'][0]['SHIPPINGADDR'] === 'Ερμού 12' && $call['data']['SALDOC'][0]['SHIPMENT'] === 4 && !isset($call['data']['ITELINES'])
    && count($call['data']['SOFTIFY']['EDIT']['CHANGES']) === 3 && $call['data']['SOFTIFY']['EDIT']['REASON'] === 'αλλαγή από πελάτη', json_encode($call['data'], JSON_UNESCAPED_UNICODE));
check('Αποστολή: ουρά (outbox) ολοκληρωμένη, ο συγχρονισμός θα ξαναδιαβάσει την παραγγελία', $od->value("SELECT status FROM outbox WHERE tenant_id = {T} AND kind = 'orderedit' AND findoc = ? ORDER BY id DESC LIMIT 1", [$o1]) === 'done'
    && $o['sync_hash'] === null);
$ev = $od->one("SELECT data FROM events WHERE tenant_id = {T} AND type = 'orderedit' AND ref = ? ORDER BY id DESC LIMIT 1", [(string) $o1]);
check('Ιστορικό: συμβάν με τα πεδία, ζωντανή ενημέρωση στις σελίδες της παραγγελίας', $ev && str_contains((string) $ev['data'], 'Τηλέφωνο')
    && in_array('order:' . $o1, \App\Services\Live::topics('orderedit', (string) $o1, []), true) && in_array('orders', \App\Services\Live::topics('orderedit', (string) $o1, []), true)
    && str_contains(\App\Services\Live::text(['type' => 'orderedit', 'fincode' => 'OE-1', 'by' => 'Χ']), 'OE-1'));

// ---------- Έγκριση
$oeUser('packer1');
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['ship_address' => 'Ερμού 20', 'courier' => '7']));
check('Packer: ο μεταφορέας δεν αλλάζει (προβολή)', isset($d['errors']['courier']) && count($d['items']) === 1 && $d['items'][0]['approval']);
$calls0 = count($oeFake->calls);
$r = Edits::submit($ord($o1), $d['items'], '');
check('Packer: η διεύθυνση περιμένει έγκριση, τίποτα δεν στάλθηκε', $r['status'] === 'approval' && count($oeFake->calls) === $calls0 && $ord($o1)['ship_address'] === 'Ερμού 12' && Edits::pendingCount() === 1);
$d2 = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['ship_address' => 'Ερμού 30']));
check('Κλείδωμα: δεύτερη αλλαγή στο ίδιο πεδίο όσο περιμένει έγκριση → όχι', isset($d2['errors']['ship_address']) && !$d2['items']);
$rid = $r['id'];
try {
    Edits::approve($rid);
    $selfOk = false;
} catch (\RuntimeException) {
    $selfOk = true;
}
check('Έγκριση: όχι δική σου αλλαγή', $selfOk && Edits::request($rid)['status'] === 'approval');
$oeUser('admin');
$ar = Edits::approve($rid, 'οκ');
$rq = Edits::request($rid);
check('Έγκριση: ο υπεύθυνος εγκρίνει → SoftOne και εφαρμογή, με το ποιος ενέκρινε', $ar['ok'] && $rq['status'] === 'done' && $ord($o1)['ship_address'] === 'Ερμού 20'
    && (int) $rq['decided_by'] === (int) Auth::id() && $rq['decision_note'] === 'οκ' && count($oeFake->calls) === $calls0 + 1);
$oeUser('packer1');
$r = Edits::submit($ord($o1), Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['ship_city' => 'Πειραιάς']))['items']);
$od->run("UPDATE orders SET ship_city = 'Βόλος' WHERE tenant_id = {T} AND findoc = ?", [$o1]);   // ο συγχρονισμός έφερε άλλη τιμή
Edits::checkConflicts();
$oeUser('admin');
try {
    Edits::approve($r['id']);
    $cf = false;
} catch (\RuntimeException $e) {
    $cf = str_contains($e->getMessage(), 'άλλαξαν');
}
check('Σύγκρουση μετά τον συγχρονισμό: η αλλαγή προς έγκριση δεν εγκρίνεται', $cf && Edits::request($r['id'])['status'] === 'conflict' && $ord($o1)['ship_city'] === 'Βόλος');
Edits::reject($r['id'], 'παλιά τιμή');
check('Απόρριψη: καταγράφεται, ξεκλειδώνει το πεδίο', Edits::request($r['id'])['status'] === 'rejected' && !isset(Edits::locked($o1)['ship_city']));

// ---------- Αποτυχία SoftOne
$oeFake->fail = 'uncertain';
$r = Edits::submit($ord($o1), Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['comments' => 'Κουδούνι 2ος']))['items']);
check('SoftOne χωρίς απάντηση: «προς έλεγχο», η παραγγελία μένει ίδια, δεν ξαναστέλνεται', !$r['ok'] && $r['status'] === 'uncertain' && $ord($o1)['comments'] === 'Αρχικό σχόλιο'
    && Edits::busy($o1) !== null && $od->value("SELECT status FROM outbox WHERE tenant_id = {T} AND kind = 'orderedit' AND findoc = ? ORDER BY id DESC LIMIT 1", [$o1]) === 'uncertain');
try {
    Edits::submit($ord($o1), [['field' => 'phone', 'mtrlines' => null, 'old' => '6911111111', 'new' => '6922222222', 'approval' => false]]);
    $blocked = false;
} catch (\RuntimeException) {
    $blocked = true;
}
check('SoftOne χωρίς απάντηση: νέα αλλαγή της παραγγελίας περιμένει την επίλυση', $blocked);
$job = $od->one("SELECT * FROM outbox WHERE tenant_id = {T} AND kind = 'orderedit' AND findoc = ? ORDER BY id DESC LIMIT 1", [$o1]);
$oeFake->fail = null;
$msg = Edits::resolveJob($job, 'done');
check('Επίλυση «πέρασε στο SoftOne»: εφαρμόζεται χωρίς νέα αποστολή', str_contains($msg, 'περασμένη') && $ord($o1)['comments'] === 'Κουδούνι 2ος' && Edits::request($r['id'])['status'] === 'done' && Edits::busy($o1) === null);
$oeFake->fail = 'fail';
$r = Edits::submit($ord($o1), Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['email' => 'maria@example.com']))['items']);
$oeFake->fail = null;
check('SoftOne αρνείται: «απέτυχε» με το μήνυμα', !$r['ok'] && $r['status'] === 'failed' && str_contains((string) $r['error'], 'Λάθος πεδίο') && $ord($o1)['email'] === null);
$job = $od->one("SELECT * FROM outbox WHERE tenant_id = {T} AND kind = 'orderedit' AND findoc = ? ORDER BY id DESC LIMIT 1", [$o1]);
Edits::resolveJob($job, 'resend');
check('Επίλυση «ξανά αποστολή»: νέα κίνηση, εφαρμόζεται', $ord($o1)['email'] === 'maria@example.com' && Edits::request($r['id'])['status'] === 'done'
    && $od->value('SELECT status FROM outbox WHERE tenant_id = {T} AND id = ?', [(int) $job['id']]) === 'cancelled');

// ---------- Γραμμές ειδών
$vs = Edits::variants(Edits::lines($o1)[0]);
check('Παραλλαγές: άλλο μέγεθος του ίδιου είδους', count($vs) === 1 && $vs[0]['item_code'] === 'OESKU-L' && $vs[0]['size'] === 'L');
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['q:1' => '3']));
check('Γραμμές: η ποσότητα μόνο μειώνεται', !$d['items'] && isset($d['errors']['line_qty:1']));
$od->run('UPDATE order_lines SET qty_picked = 2 WHERE tenant_id = {T} AND findoc = ? AND mtrlines = 1', [$o1]);
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['q:1' => '1', 'v:1' => '770012']));
check('Γραμμές: όχι κάτω από τα συλλεγμένα, όχι αλλαγή μεγέθους αν μαζεύτηκε', isset($d['errors']['line_qty:1'], $d['errors']['line_variant:1']));
$od->run('UPDATE order_lines SET qty_picked = 0 WHERE tenant_id = {T} AND findoc = ? AND mtrlines = 1', [$o1]);
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['q:1' => '1', 'v:1' => '770012', 'q:2' => '0']));
$r = Edits::submit($ord($o1), $d['items'], 'ο πελάτης άλλαξε μέγεθος');
$call = end($oeFake->calls);
$ls = Edits::lines($o1);
check('Γραμμές: μείωση, αλλαγή μεγέθους, αφαίρεση → SoftOne και εφαρμογή', $r['ok'] && count($ls) === 1 && (float) $ls[0]['qty_open'] == 1.0 && $ls[0]['item_code'] === 'OESKU-L'
    && (int) $ls[0]['mtrl'] === 770012 && (float) $ls[0]['lineval'] == 30.0, json_encode($r, JSON_UNESCAPED_UNICODE));
check('Γραμμές: στέλνονται όλες οι γραμμές που μένουν (MTRLINES, MTRL, QTY1), η αφαιρεμένη όχι', count($call['data']['ITELINES']) === 1 && $call['data']['ITELINES'][0]['MTRLINES'] === 1
    && $call['data']['ITELINES'][0]['QTY1'] == 1.0 && $call['data']['ITELINES'][0]['MTRL'] === 7700 && count($call['data']['SOFTIFY']['EDIT']['CHANGES']) === 3);

// ---------- Πρόσθετο πεδίο του SoftOne
$cfg = Fields::config();
$cfg['custom'] = ['x_delivery' => ['label' => 'Ώρα παράδοσης', 'type' => 'select', 'options' => ['Πρωί', 'Απόγευμα'], 'path' => 'SALDOC.CCCDELIVERY', 'sync' => 'CCCDELIVERY', 'states' => ['open'], 'on' => true]];
Fields::save($cfg);
check('Πρόσθετο πεδίο: κρατιέται από τον συγχρονισμό (orders.extra)', Settings::get('sync.extra_keys') === ['CCCDELIVERY']
    && \App\Services\OrderSync::extra(['CCCDELIVERY' => 'Πρωί', 'Άλλο' => 1]) === ['CCCDELIVERY' => 'Πρωί']);
$od->run('UPDATE orders SET extra = ? WHERE tenant_id = {T} AND findoc = ?', [json_encode(['CCCDELIVERY' => 'Πρωί']), $o1]);
$xf = Fields::get('x_delivery');
$d = Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['x_delivery' => 'Βράδυ']));
check('Πρόσθετο πεδίο: τρέχουσα τιμή, μόνο από τη λίστα', Fields::value($xf, $ord($o1)) === 'Πρωί' && isset($d['errors']['x_delivery']));
$r = Edits::submit($ord($o1), Edits::diff($ord($o1), Edits::lines($o1), $form($o1, ['x_delivery' => 'Απόγευμα']))['items']);
$call = end($oeFake->calls);
check('Πρόσθετο πεδίο: στέλνεται στο πεδίο του SoftOne και γράφεται τοπικά', $r['ok'] && $call['data']['SALDOC'][0]['CCCDELIVERY'] === 'Απόγευμα'
    && $call['data']['SOFTIFY']['EDIT']['CHANGES'][0]['FIELD'] === 'CCCDELIVERY' && Fields::value($xf, $ord($o1)) === 'Απόγευμα');

// ---------- Μαζική αλλαγή
$rows = Edits::bulkCheck('courier', '7', ['OE-1', (string) $o3, 'OE-2', 'XX-999', 'OE-1']);
check('Μαζική: εκκρεμής με άλλο μεταφορέα → ναι, ίδια τιμή / voucher / άγνωστη → όχι', $rows[0]['ok'] && !$rows[1]['ok'] && str_contains($rows[1]['reason'], 'ήδη')
    && !$rows[2]['ok'] && !$rows[3]['ok'] && $rows[3]['reason'] === 'Δεν βρέθηκε' && !$rows[4]['ok'], json_encode($rows, JSON_UNESCAPED_UNICODE));
$br = Edits::bulkRun('courier', '7', ['OE-1', (string) $o3], 'απεργία');
check('Μαζική: ένα αίτημα ανά παραγγελία, με κοινή σήμανση', $br['rows'][0]['ok'] && $ord($o1)['courier_code'] === '7'
    && (int) $od->value('SELECT COUNT(*) FROM oe_requests WHERE tenant_id = {T} AND bulk = ?', [$br['bulk']]) === 1);

// ---------- Payload (Ρυθμίσεις → Payloads) και σελίδες
$req = ['id' => 1, 'user_id' => Auth::id(), 'reason' => '', 'items' => [['field' => 'comments', 'mtrlines' => null, 'old_value' => '', 'new_value' => 'Νέο']]];
$data = Edits::payload($ord($o1), Edits::lines($o1), $req);
$cust = \App\Services\ApiPayload::build('orderedit', ['object' => 'SALDOC', 'data' => $data]);
Settings::set('soft1.api', 'standard');
$std = \App\Services\ApiPayload::build('orderedit', ['object' => 'SALDOC', 'data' => $data]);
Settings::set('soft1.api', null);
check('Payload: custom με CHANGES και FINDOC, τυπικό setData με KEY, χωρίς το μπλοκ SOFTIFY', $cust['FINDOC'] === $o1 && count($cust['CHANGES']) === 1 && !isset($cust['data']['SOFTIFY'])
    && $std['service'] === 'setData' && $std['KEY'] === (string) $o1 && $std['data']['SALDOC'][0]['COMMENTS'] === 'Νέο' && !isset($std['CHANGES']), json_encode([$cust, $std], JSON_UNESCAPED_UNICODE));
check('Payload: δείγμα για την προεπισκόπηση', isset(\App\Services\ApiPayload::preview('orderedit')['final']) && isset(\App\Services\ApiPayload::CALLS['orderedit']));

$_SERVER['REQUEST_URI'] = '/orders/' . $o1 . '/edit';
$C = new \Modules\Orderedit\Controller();
$html = $C->edit((string) $o1);
check('Σελίδα επεξεργασίας: πεδία, γραμμές, ιστορικό', str_contains($html, 'Επεξεργασία παραγγελίας') && str_contains($html, 'name="f[phone]"') && str_contains($html, 'name="q[1]"')
    && substr_count($html, 'Έλεγχος αλλαγών</button>') === 2 && str_contains($html, 'Ιστορικό παραγγελίας') && str_contains($html, 'Στο SoftOne'));
$html2 = $C->edit((string) $o2);
check('Σελίδα επεξεργασίας: με voucher η διεύθυνση κλειδωμένη με την αιτία', str_contains($html2, 'name="f[ship_address]"') && str_contains($html2, 'ακυρώστε το πρώτα') && str_contains($html2, 'disabled'));
$_POST = ['f' => ['phone' => '6933333333'], 'base' => ['phone' => $ord($o1)['phone']], 'reason' => '', 'step' => 'preview'];
$prev = $C->save((string) $o1);
$_POST = [];
check('Σελίδα επεξεργασίας: «Τι θα αλλάξει» πριν την αποθήκευση, χωρίς αποστολή', str_contains($prev, 'Τι θα αλλάξει') && str_contains($prev, '6933333333') && $ord($o1)['phone'] !== '6933333333');
$_GET = ['fix' => ['ship_address' => 'Ερμού 22', 'ship_zip' => '10563', 'ship_city' => $ord($o1)['ship_city']]];
$_SERVER['REQUEST_METHOD'] = 'GET';
$calls0 = count($oeFake->calls);
$hf = $C->edit((string) $o1);
$_GET = [];
check('Διόρθωση από AI: ανοίγει στο «Τι θα αλλάξει» μόνο με ό,τι διαφέρει, χωρίς αποθήκευση', str_contains($hf, 'Τι θα αλλάξει') && str_contains($hf, 'Πρόταση του ελέγχου διεύθυνσης AI')
    && str_contains($hf, 'Ερμού 22') && str_contains($hf, '<span class="muted">1 αλλαγή') && $ord($o1)['ship_address'] !== 'Ερμού 22' && count($oeFake->calls) === $calls0);
$oeUser('picker1');
$_GET = ['fix' => ['ship_address' => 'Ερμού 22']];
$hp2 = $C->edit((string) $o1);
$_GET = [];
$oeUser('admin');
check('Διόρθωση από AI: χωρίς δικαίωμα αλλαγής → μήνυμα, όχι προεπισκόπηση', !str_contains($hp2, 'Πρόταση του ελέγχου διεύθυνσης AI') && str_contains($hp2, 'oe-err'));
$panel = (new \App\Controllers\OrdersController())->show((string) $o1);
check('Καρτέλα παραγγελίας: κουμπί επεξεργασίας και πρόσθετο πεδίο', str_contains($panel, '/orders/' . $o1 . '/edit') && str_contains($panel, 'Ώρα παράδοσης'));
foreach (['index' => [], 'setup' => [], 'bulk' => []] as $m => $_) {
    $ok = true;
    try {
        $h = $C->$m();
        $ok = is_string($h) && strlen($h) > 500;
    } catch (\Throwable $e) {
        $ok = false;
        echo '   ', $m, ': ', $e->getMessage(), "\n";
    }
    check("Σελίδα $m: εμφανίζεται", $ok);
}
$_SERVER['REQUEST_URI'] = '/m/orderedit';
$idx = $C->index();
check('Μενού: χωρίς στοιχείο στο μενού· είσοδος από τις Ρυθμίσεις', !str_contains($idx, 'href="/m/orderedit"') && str_contains($idx, 'class="btn back-btn" href="/settings#orderedit"') && str_contains($html, 'class="btn back-btn"')
    && in_array('orderedit', array_column(Modules::panes(), 0), true));
$_SERVER['REQUEST_URI'] = '/settings';
$sp = (new \App\Controllers\SettingsController())->index();
preg_match_all('/data-grp="([a-z]+)"/', $sp, $gm);
$grpOf = static function (string $k) use ($sp): ?string { return preg_match('/data-grp="([a-z]+)"(?:(?!data-grp=).)*?data-pane="' . $k . '"/s', $sp, $m) ? $m[1] : null; };
check('Ρυθμίσεις: μενού σε ομάδες, με τη σωστή σειρά και την ενότητα του module στη ροή αποθήκης', $gm[1] === ['softone', 'flow', 'ship', 'station', 'integr', 'system']
    && $grpOf('payloads') === 'softone' && $grpOf('orderedit') === 'flow' && $grpOf('modules') === 'system' && $grpOf('printing') === 'station' && substr_count($sp, 'data-grp-toggle aria-expanded') === 6, json_encode($gm[1]));
$pane = partial('@orderedit/settings');
check('Ρυθμίσεις → Αλλαγές παραγγελιών: σύνδεσμοι έγκρισης, πεδίων, μαζικής', str_contains($pane, 'href="/m/orderedit"') && str_contains($pane, '/m/orderedit/setup') && str_contains($pane, '/m/orderedit/bulk'));
$oeUser('packer1');
$_SERVER['REQUEST_URI'] = '/orders/' . $o1 . '/edit';
$hp = $C->edit((string) $o1);
check('Σελίδα επεξεργασίας (packer): μεταφορέας κλειδωμένος, διεύθυνση «με έγκριση»', str_contains($hp, 'με έγκριση') && preg_match('/name="f\\[courier\\]"\\s+disabled/', $hp) === 1 && str_contains($hp, 'προβολή'));
$oeUser('admin');

// ---------- Τοπική ενημέρωση (ρύθμιση): και τοπικά αν αποτύχει το SoftOne · μόνο τοπικά
$o4 = 870004;
$od->insert('orders', ['findoc' => $o4, 'fincode' => 'OE-4', 'customer_name' => 'Ελένη Τ.', 'phone' => '6900000004', 'ship_address' => 'Πατησίων 4', 'ship_city' => 'Αθήνα',
    'courier_code' => '7', 'courier_name' => 'ACS', 'comments' => 'Σχόλιο', 'status' => 'open', 'synced_at' => now(), 'seen_at' => now(), 'sync_hash' => 'h4']);
$od->insert('order_lines', ['findoc' => $o4, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 770021, 'erp_mtrl' => 7701, 'item_code' => 'OESKU-B', 'item_name' => 'Τσάντα', 'qty_ordered' => 1, 'qty_open' => 1, 'price' => 50, 'lineval' => 50]);
$od->insert('order_lines', ['findoc' => $o4, 'mtrlines' => 2, 'linenum' => 2, 'mtrl' => 770011, 'erp_mtrl' => 7700, 'item_code' => 'OESKU-M', 'item_name' => 'Φόρεμα', 'qty_ordered' => 2, 'qty_open' => 2, 'price' => 30, 'lineval' => 60]);
$setLocal = static function (string $m): void { $c = Fields::config(); $c['local'] = $m; Fields::save($c); };
check('Τοπική ενημέρωση: προεπιλογή «μόνο όταν περάσει στο SoftOne»', Fields::localMode() === 'erp');
$setLocal('fallback');
$oeFake->fail = 'fail';
$d = Edits::diff($ord($o4), Edits::lines($o4), $form($o4, ['phone' => '6911111114']));
$r = Edits::submit($ord($o4), $d['items']);
$rq = Edits::request($r['id']);
check('«Και τοπικά»: το SoftOne απέτυχε → η εφαρμογή ενημερώθηκε, η αποστολή μένει «απέτυχε» για επίλυση',
    !$r['ok'] && $r['local'] && $r['status'] === 'failed' && $ord($o4)['phone'] === '6911111114' && $rq['local_at'] !== null && $ord($o4)['sync_hash'] === 'h4', json_encode($r, JSON_UNESCAPED_UNICODE));
// Ο συγχρονισμός ξαναγράφει την παλιά τιμή του SoftOne → η τοπική αλλαγή ξαναεφαρμόζεται
$od->run('UPDATE orders SET phone = ? WHERE tenant_id = {T} AND findoc = ?', ['6900000004', $o4]);
Edits::onSync($od, $o4);
$kept = $ord($o4)['phone'];
// Το SoftOne άλλαξε το πεδίο σε τρίτη τιμή → υπερισχύει το SoftOne
$od->run('UPDATE orders SET phone = ? WHERE tenant_id = {T} AND findoc = ?', ['6933333334', $o4]);
Edits::onSync($od, $o4);
check('Συγχρονισμός: η τοπική αλλαγή κρατιέται, εκτός αν το SoftOne άλλαξε το πεδίο σε άλλη τιμή', $kept === '6911111114' && $ord($o4)['phone'] === '6933333334');
$od->run('UPDATE orders SET phone = ? WHERE tenant_id = {T} AND findoc = ?', ['6911111114', $o4]);
$oeFake->fail = null;
$od->update('oe_requests', ['status' => 'approval'], 'id = ?', [$r['id']]);
$rs = Edits::send($r['id']);
check('Ξανά αποστολή: η ήδη τοπική τιμή δεν θεωρείται σύγκρουση· περνά στο SoftOne', $rs['ok'] && Edits::request($r['id'])['status'] === 'done', json_encode($rs, JSON_UNESCAPED_UNICODE));
// Ακύρωση αλλαγής που ίσχυε τοπικά → επιστρέφουν οι τιμές του SoftOne στον επόμενο συγχρονισμό
$oeFake->fail = 'fail';
$d = Edits::diff($ord($o4), Edits::lines($o4), $form($o4, ['ship_city' => 'Πειραιάς']));
$r2 = Edits::submit($ord($o4), $d['items']);
$od->run('UPDATE orders SET sync_hash = ? WHERE tenant_id = {T} AND findoc = ?', ['h4', $o4]);
Edits::cancel($r2['id']);
check('Ακύρωση τοπικής αλλαγής: η παραγγελία ξαναδιαβάζεται από το SoftOne', $ord($o4)['sync_hash'] === null && Edits::request($r2['id'])['status'] === 'cancelled');
$od->run("UPDATE orders SET ship_city = 'Αθήνα', sync_hash = 'h4' WHERE tenant_id = {T} AND findoc = ?", [$o4]);
// Μόνο τοπικά: τίποτα στο SoftOne, ούτε στο outbox
$oeFake->fail = null;
$setLocal('local');
$nCalls = count($oeFake->calls);
$nOut = (int) $od->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND kind = 'orderedit'");
$d = Edits::diff($ord($o4), Edits::lines($o4), $form($o4, ['comments' => 'Μόνο εδώ', 'q:2' => 0]));
$r3 = Edits::submit($ord($o4), $d['items']);
$gone = !$od->value('SELECT COUNT(*) FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND mtrlines = 2', [$o4]);
check('«Μόνο τοπικά»: αλλάζει η εφαρμογή (κεφαλίδα και γραμμές), χωρίς κλήση SoftOne',
    $r3['ok'] && $r3['status'] === 'local' && $ord($o4)['comments'] === 'Μόνο εδώ' && $gone && count($oeFake->calls) === $nCalls
    && (int) $od->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND kind = 'orderedit'") === $nOut, json_encode([$r3, $d['errors']], JSON_UNESCAPED_UNICODE));
$od->insert('order_lines', ['findoc' => $o4, 'mtrlines' => 2, 'linenum' => 2, 'mtrl' => 770011, 'erp_mtrl' => 7700, 'item_code' => 'OESKU-M', 'item_name' => 'Φόρεμα', 'qty_ordered' => 2, 'qty_open' => 2, 'price' => 30, 'lineval' => 60]);
$od->run("UPDATE orders SET comments = 'Σχόλιο' WHERE tenant_id = {T} AND findoc = ?", [$o4]);
Edits::onSync($od, $o4);
check('Συγχρονισμός μετά από «μόνο τοπικά»: ξαναεφαρμόζεται σχόλιο και διαγραφή γραμμής', $ord($o4)['comments'] === 'Μόνο εδώ'
    && !$od->value('SELECT COUNT(*) FROM order_lines WHERE tenant_id = {T} AND findoc = ? AND mtrlines = 2', [$o4]));
$_SERVER['REQUEST_URI'] = '/m/orderedit/setup';
$_GET['tab'] = 'erp';
$sh = $C->setup();
check('Ρυθμίσεις: επιλογή «Ενημέρωση δεδομένων εφαρμογής»', str_contains($sh, 'name="local"') && str_contains($sh, 'value="local" selected'));
unset($_GET['tab']);
// Ιστορικό παραγγελίας: αλλαγές + συμβάντα σε ένα χρονολόγιο, με φίλτρα στη σελίδα
event('voucher', (string) $o4, ['carrier' => 'acs', 'number' => 'V-TL-1', 'parcels' => 2]);
event('order.shortage', 'OE-4', ['findoc' => $o4, 'decision' => 'partial', 'short' => 1, 'picked' => 1]);
event('order.shortage', 'OE-4', ['findoc' => 999, 'decision' => 'wait']);   // ίδιος κωδικός, άλλη παραγγελία
$tl = \Modules\Orderedit\Timeline::build($ord($o4), array_column(Edits::lines($o4), null, 'mtrlines'));
$cats = array_count_values(array_column($tl, 'cat'));
$v = array_values(array_filter($tl, static fn($i) => $i['cat'] === 'ship'));
$s = array_values(array_filter($tl, static fn($i) => $i['cat'] === 'short'));
check('Ιστορικό: αλλαγές και συμβάντα (voucher, έλλειψη) με λεπτομέρειες, χωρίς συμβάντα άλλης παραγγελίας, νεότερα πρώτα',
    ($cats['edit'] ?? 0) === 3 && count($v) === 1 && str_contains($v[0]['detail'], 'V-TL-1') && str_contains($v[0]['detail'], '2 δέματα')
    && count($s) === 1 && str_contains($s[0]['detail'], 'Μερική αποστολή') && $tl[0]['at'] >= end($tl)['at'], json_encode($tl, JSON_UNESCAPED_UNICODE));
$_SERVER['REQUEST_URI'] = '/orders/' . $o4 . '/edit';
$hp4 = $C->edit((string) $o4);
check('Ιστορικό στη σελίδα: κατηγορίες, αναζήτηση, κατάσταση, ταξινόμηση, «Θέλουν ενέργεια», CSV', str_contains($hp4, 'data-oe-tl') && str_contains($hp4, 'data-tl-cat="ship"')
    && str_contains($hp4, 'data-tl-q') && str_contains($hp4, 'data-tl-sort') && str_contains($hp4, 'data-tl-act') && str_contains($hp4, 'data-tl-csv') && str_contains($hp4, 'Μόνο τοπικά'));
$od->run("DELETE FROM events WHERE tenant_id = {T} AND ((ref = ? AND type = 'voucher') OR (ref = 'OE-4' AND type = 'order.shortage'))", [(string) $o4]);
$setLocal('erp');
$od->run('DELETE FROM oe_items WHERE tenant_id = {T} AND request_id IN (SELECT id FROM oe_requests WHERE tenant_id = {T} AND findoc = ?)', [$o4]);
$od->run('DELETE FROM oe_requests WHERE tenant_id = {T} AND findoc = ?', [$o4]);
$od->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$o4]);
$od->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc = ?', [$o4]);

// ---------- Καθαρισμός
$od->run('DELETE FROM oe_items WHERE tenant_id = {T} AND request_id IN (SELECT id FROM oe_requests WHERE tenant_id = {T} AND findoc IN (?, ?, ?))', [$o1, $o2, $o3]);
$od->run('DELETE FROM oe_requests WHERE tenant_id = {T} AND findoc IN (?, ?, ?)', [$o1, $o2, $o3]);
$od->run("DELETE FROM outbox WHERE tenant_id = {T} AND kind = 'orderedit'");
$od->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc IN (?, ?, ?)', [$o1, $o2, $o3]);
$od->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc IN (?, ?, ?)', [$o1, $o2, $o3]);
$od->run("UPDATE roles SET perms = ? WHERE tenant_id = {T} AND code = 'packer'", [$packRole['perms']]);
Auth::resetRoles();
Settings::set('orderedit', null);
Settings::set('sync.extra_keys', null);
Fields::reset();
Settings::set('modules', $modsBefore);
Modules::flush();
App::resetSoft1();
