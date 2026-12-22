<?php
declare(strict_types=1);

/** Tests: module «Επιστροφές & αλλαγές» (scan, έλεγχος, αλλαγές, τρόποι επιστροφής χρημάτων, gift cards, πάροχοι API, SoftOne, σελίδες). Φορτώνεται από το tests/run.php. */

use App\Core\App;
use App\Core\Auth;
use App\Core\Crypto;
use App\Core\Modules;
use App\Core\Settings;
use App\Soft1\Soft1Exception;
use Modules\Returns\Closing;
use Modules\Returns\GiftCards;
use Modules\Returns\Payments;
use Modules\Returns\ProviderException;
use Modules\Returns\Providers;
use Modules\Returns\Refunds;
use Modules\Returns\Returns;
use Modules\Returns\Wrapp;

echo "▶ Επιστροφές & αλλαγές\n";
$rd = App::db();
$rtUser = static function (string $username) use ($rd): void {
    $_SESSION['uid'] = (int) $rd->value('SELECT id FROM users WHERE tenant_id = {T} AND username = ?', [$username]);
    (new ReflectionClass(Auth::class))->setStaticPropertyValue('user', null);
};
$rtUser('admin');
$rtModsBefore = Settings::get('modules');
Modules::saveFrom(['mod' => array_fill_keys(array_keys(Modules::all()), 1)]);
Modules::flush();
Settings::set('returns', null);
Returns::reset();
check('Module: ενεργοποιείται, πίνακες με φίλτρο εταιρείας, μενού και ενότητα ρυθμίσεων', Modules::on('returns')
    && !array_diff(['rt_returns', 'rt_lines', 'rt_refunds', 'rt_giftcards', 'rt_gc_moves', 'rt_log'], Modules::tables())
    && in_array('returns', array_column(Modules::menu('Ροή εργασίας'), 0), true) && Modules::permOwner('returns.refund') === 'returns');

// Ψεύτικο SoftOne
$rtFake = new class implements \App\Soft1\Client {
    public array $calls = [];
    public ?string $fail = null;
    public function pendingOrders(): array { return []; }
    public function purchaseOrders(?int $findoc = null): array { return []; }
    public function setData(string $object, array $data, ?string $key = null): array
    {
        $this->calls[] = ['object' => $object, 'data' => $data, 'key' => $key];
        if ($this->fail) {
            throw new Soft1Exception($this->fail === 'uncertain' ? 'Λήξη χρόνου' : 'Λάθος σειρά', $this->fail === 'uncertain');
        }
        return ['id' => '990001', 'fincode' => 'ΠΙΣ-0001'];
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
(new ReflectionProperty(App::class, 'soft1'))->setValue(null, $rtFake);

// Παραγγελία με 3 γραμμές (με έκπτωση στη 2η), και άλλη παραγγελία με άλλο μέγεθος του ίδιου μοντέλου (για αλλαγή)
[$ro1, $ro2] = [880001, 880002];
$rd->insert('orders', ['findoc' => $ro1, 'fincode' => 'RT-ORD-1', 'customer_name' => 'Ελένη Δ.', 'phone' => '6911111111', 'email' => 'eleni@example.test', 'payment_name' => 'Viva (1866)',
    'voucher' => 'VRT777', 'status' => 'closed', 'executed_at' => date('Y-m-d H:i:s', strtotime('-40 days')), 'trdr' => 5501, 'erp_findoc' => '77001', 'erp_doc' => 'ΤΔΑ-100',
    'synced_at' => now(), 'seen_at' => now(), 'extra' => json_encode(['viva_txn' => 'b1a2c3d4-0000-1111-2222-333344445555'])]);
$rd->insert('orders', ['findoc' => $ro2, 'fincode' => 'RT-ORD-2', 'customer_name' => 'Άλλος', 'status' => 'closed', 'executed_at' => now(), 'synced_at' => now(), 'seen_at' => now()]);
$rd->insert('order_lines', ['findoc' => $ro1, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 880011, 'erp_mtrl' => 8800, 'dim1' => 2, 'item_code' => 'RTSKU-M', 'barcode' => '5200000000011',
    'model_code' => 'RTMOD', 'item_name' => 'Φούστα', 'color' => 'Μπλε', 'size' => 'M', 'size_sort' => 2, 'qty_ordered' => 2, 'qty_open' => 0, 'qty_short' => 0, 'price' => 40, 'lineval' => 80]);
$rd->insert('order_lines', ['findoc' => $ro1, 'mtrlines' => 2, 'linenum' => 2, 'mtrl' => 880021, 'erp_mtrl' => 8802, 'item_code' => 'RTSKU-BAG', 'barcode' => '5200000000028',
    'item_name' => 'Τσάντα', 'qty_ordered' => 1, 'qty_open' => 0, 'qty_short' => 0, 'price' => 50, 'lineval' => 45]);
$rd->insert('order_lines', ['findoc' => $ro1, 'mtrlines' => 3, 'linenum' => 3, 'mtrl' => 880031, 'item_code' => 'RTSKU-SHORT', 'item_name' => 'Ζώνη', 'qty_ordered' => 1, 'qty_open' => 0, 'qty_short' => 1, 'price' => 10, 'lineval' => 10]);
$rd->insert('order_lines', ['findoc' => $ro2, 'mtrlines' => 1, 'linenum' => 1, 'mtrl' => 880012, 'erp_mtrl' => 8800, 'dim1' => 3, 'item_code' => 'RTSKU-L', 'model_code' => 'RTMOD', 'item_name' => 'Φούστα',
    'color' => 'Μπλε', 'size' => 'L', 'size_sort' => 3, 'qty_ordered' => 1, 'qty_open' => 0, 'price' => 45, 'lineval' => 45]);
$rd->upsert('stock', ['mtrl' => 880012, 'qty' => 4, 'updated_at' => now()], ['mtrl']);

// ---------- Εύρεση παραγγελίας, δημιουργία
$fo = static fn(string $q) => array_column(Returns::findOrders($q), 'findoc');
check('Εύρεση παραγγελίας: αριθμός, voucher, τηλέφωνο, email· με ημέρες από την αποστολή και «εκτός περιθωρίου»', in_array($ro1, $fo('RT-ORD-1'))
    && in_array($ro1, $fo('VRT777')) && in_array($ro1, $fo('6911111111')) && in_array($ro1, $fo('eleni@example')) && !in_array($ro1, $fo('ΚΑΝΕΝΑ-ΤΕΤΟΙΟ'))
    && (Returns::findOrders('RT-ORD-1')[0]['late'] ?? false) === true && (int) Returns::findOrders('RT-ORD-1')[0]['days'] >= 39);
$id = Returns::create(['findoc' => $ro1, 'received' => true]);
$r = Returns::get($id);
$ls = array_column(Returns::lines($id), null, 'item_code');
check('Δημιουργία: κωδικός RT-, στοιχεία πελάτη/πληρωμής από την παραγγελία, όλες οι γραμμές με 0, πουλήθηκαν = παραγγελία − ελλείψεις, τιμή μονάδας μετά την έκπτωση',
    str_starts_with($r['code'], 'RT-') && $r['status'] === 'received' && $r['customer_name'] === 'Ελένη Δ.' && $r['payment_name'] === 'Viva (1866)' && count($ls) === 3
    && (float) $ls['RTSKU-M']['qty'] === 0.0 && (float) $ls['RTSKU-M']['qty_sold'] === 2.0 && (float) $ls['RTSKU-SHORT']['qty_sold'] === 0.0
    && abs((float) $ls['RTSKU-BAG']['price'] - 45.0) < 0.001, json_encode($ls, JSON_UNESCAPED_UNICODE));
$bad = null;
try {
    Returns::create(['findoc' => 123456789]);
} catch (\RuntimeException $e) {
    $bad = $e->getMessage();
}
check('Δημιουργία: άγνωστη παραγγελία → σφάλμα', $bad !== null);

// ---------- Scan
$s1 = Returns::scan($id, '5200000000011');
$s2 = Returns::scan($id, 'RTSKU-M');
$s3 = Returns::scan($id, '5200000000011');
$s4 = Returns::scan($id, 'XYZ-NOPE');
$s5 = Returns::scan($id, 'RTSKU-SHORT');
check('Scan: barcode ή κωδικός +1, μέχρι όσα πουλήθηκαν· άγνωστο ή είδος που δεν στάλθηκε → μήνυμα', $s1['ok'] && $s2['ok'] && !$s3['ok'] && !$s4['ok'] && !$s5['ok']
    && (float) Returns::lines($id)[0]['qty'] === 2.0 && str_contains($s4['msg'], 'RT-ORD-1'), json_encode([$s3, $s4, $s5], JSON_UNESCAPED_UNICODE));
check('Scan: τα ποσά υπολογίζονται αμέσως', abs((float) Returns::get($id)['items_value'] - 80.0) < 0.001);

// ---------- Γραμμές: λόγος, κατάσταση, αλλαγή, ποσά
$lid = array_column(Returns::lines($id), 'id', 'item_code');
$vars = Returns::variants(array_column(Returns::lines($id), null, 'item_code')['RTSKU-M']);
check('Αλλαγή: μεγέθη του ίδιου μοντέλου με απόθεμα', count($vars) === 1 && $vars[0]['mtrl'] === 880012 && (float) $vars[0]['stock'] === 4.0 && abs($vars[0]['price'] - 45.0) < 0.001);
$err = Returns::saveLines($id, ['l' => [
    $lid['RTSKU-M'] => ['qty' => '1', 'reason' => 'small', 'cond' => 'resell', 'restock' => '1', 'exchange' => '880012', 'bin' => 'R-01'],
    $lid['RTSKU-BAG'] => ['qty' => '5', 'reason' => 'defective', 'cond' => 'defective', 'note' => 'Σκισμένη φόδρα'],
], 'h' => ['shipping_refund' => '3,50', 'fee' => '0', 'kind' => 'exchange']]);
$ls = array_column(Returns::lines($id), null, 'item_code');
$r = Returns::get($id);
$t = Returns::totals($r, Returns::lines($id));
check('Γραμμές: ποσότητα πάνω από όσα πουλήθηκαν → σφάλμα και περιορισμός· ελαττωματικό όχι στο ράφι· αλλαγή μεγέθους με τιμή',
    count($err) === 1 && str_contains($err[0], 'RTSKU-BAG') && (float) $ls['RTSKU-BAG']['qty'] === 1.0 && (int) $ls['RTSKU-BAG']['restock'] === 0 && $ls['RTSKU-BAG']['note'] === 'Σκισμένη φόδρα'
    && (int) $ls['RTSKU-M']['exchange_mtrl'] === 880012 && str_contains((string) $ls['RTSKU-M']['exchange_label'], 'L') && $ls['RTSKU-M']['bin'] === 'R-01', json_encode($err, JSON_UNESCAPED_UNICODE));
check('Ποσά: είδη 40 + 45, αλλαγή −45, μεταφορικά +3,50 → 43,50· ευθύνη καταστήματος', abs($t['items'] - 85.0) < 0.001 && abs($t['exchange'] - 45.0) < 0.001
    && abs($t['due'] - 43.5) < 0.001 && $t['shop_fault'] && $r['kind'] === 'exchange' && abs((float) $r['due'] - 43.5) < 0.001, json_encode($t));

// ---------- Έλεγχος
$rd->update('rt_lines', ['reason' => null], 'id = ?', [$lid['RTSKU-BAG']]);
$ie = Returns::inspect($id);
check('Έλεγχος: χωρίς λόγο δεν ολοκληρώνεται', count($ie) === 1 && str_contains($ie[0], 'RTSKU-BAG') && Returns::get($id)['status'] === 'received');
$rd->update('rt_lines', ['reason' => 'defective'], 'id = ?', [$lid['RTSKU-BAG']]);
$ie = Returns::inspect($id);
$r = Returns::get($id);
check('Έλεγχος: κλειδώνει, σβήνει τις γραμμές με 0, «Προς επιστροφή χρημάτων»· χωρίς αυτόματο SoftOne (προεπιλογή: με κουμπί)', !$ie && $r['status'] === 'refund'
    && count(Returns::lines($id)) === 2 && $r['inspected_at'] && !$rtFake->calls && !Returns::editable($r));
check('Έλεγχος: μετά το κλείδωμα scan / αλλαγές γραμμών απορρίπτονται', !Returns::scan($id, 'RTSKU-M')['ok'] && Returns::saveLines($id, ['l' => []]) !== []);
check('Ξανά σε έλεγχο και πάλι ολοκλήρωση', Returns::reopen($id) === null && Returns::get($id)['status'] === 'received' && !Returns::inspect($id) && Returns::get($id)['status'] === 'refund');

// ---------- Τρόποι επιστροφής χρημάτων
Settings::set('returns', ['cash_max' => 20, 'approve_over' => 0, 'refunds' => ['giftcard' => ['prefix' => 'TG', 'months' => 12, 'bonus' => 10], 'txn_field' => 'viva_txn']]);
Returns::reset();
check('Τρόποι: προεπιλεγμένοι ενεργοί, «όπως πληρώθηκε» από τον τρόπο πληρωμής, ID συναλλαγής από την παραγγελία', isset(Refunds::enabled()['cash'], Refunds::enabled()['viva'], Refunds::enabled()['giftcard_recharge'])
    && !isset(Refunds::enabled()['stripe']) && Refunds::suggest('Viva (1866)') === 'viva' && Refunds::suggest('PayPal') === 'paypal' && Refunds::suggest('Αντικαταβολή ACS') === 'bank'
    && Refunds::suggest('Giftcard + Viva') === 'viva' && Refunds::suggest('') === null && Refunds::orderTxn($ro1) === 'b1a2c3d4-0000-1111-2222-333344445555');
check('IBAN: έλεγχος mod 97 και μήκους, μορφή και απόκρυψη', Refunds::ibanValid('GR16 0110 1250 0000 0001 2300 695') && !Refunds::ibanValid('GR16 0110 1250 0000 0001 2300 696')
    && !Refunds::ibanValid('GR1601101250000000012300') && Refunds::ibanValid('DE89370400440532013000') && Refunds::ibanFormat('GR1601101250000000012300695') === 'GR16 0110 1250 0000 0001 2300 695'
    && !str_contains(Refunds::ibanMask('GR1601101250000000012300695'), '0001 2300'));
$rf = static fn(array $in) => Refunds::add($id, $in);
$a1 = $rf(['method' => 'cash', 'amount' => '25', 'now' => '1']);
$a2 = $rf(['method' => 'cash', 'amount' => '100', 'now' => '1']);
$a3 = $rf(['method' => 'bank', 'amount' => '10', 'iban' => 'GR16 0110 1250 0000 0001 2300 696', 'beneficiary' => 'Ελένη Δ.']);
$a4 = $rf(['method' => 'stripe', 'amount' => '5']);
check('Επικύρωση: όριο μετρητών, ποσό πάνω από το υπόλοιπο, λάθος IBAN, ανενεργός τρόπος', !$a1['ok'] && str_contains($a1['error'], '20,00') && !$a2['ok'] && !$a3['ok'] && str_contains($a3['error'], 'IBAN') && !$a4['ok']);
$c1 = $rf(['method' => 'cash', 'amount' => '10', 'now' => '1']);
check('Μετρητά «έγινε τώρα»: ολοκληρώνεται αμέσως, μένουν 33,50', $c1['ok'] && $c1['status'] === 'done' && abs(Refunds::remaining(Returns::get($id)) - 33.5) < 0.001
    && abs((float) Returns::get($id)['refunded'] - 10.0) < 0.001);
$g1 = $rf(['method' => 'giftcard_new', 'amount' => '10', 'email' => 'eleni@example.test']);
$card = GiftCards::find((string) Refunds::get($g1['id'])['reference']);
check('Νέα gift card: εκδίδεται με μπόνους 10%, πρόθεμα, λήξη, κίνηση έκδοσης', $g1['ok'] && $g1['status'] === 'done' && $card && str_starts_with($card['code'], 'TG-')
    && abs($card['balance'] - 11.0) < 0.001 && (float) Refunds::get($g1['id'])['bonus'] === 1.0 && $card['expires_at'] === date('Y-m-d', strtotime('+12 months'))
    && $card['source'] === 'return' && count(GiftCards::moves((int) $card['id'])) === 1, json_encode($g1, JSON_UNESCAPED_UNICODE));
$g2 = $rf(['method' => 'giftcard_recharge', 'amount' => '2', 'code' => 'XX-NOPE-0000']);
$g3 = $rf(['method' => 'giftcard_recharge', 'amount' => '2', 'code' => strtolower(str_replace('-', '', $card['code']))]);
$g4 = $rf(['method' => 'giftcard_recharge', 'amount' => '1', 'code' => 'ESHOP-GIFT-42', 'register' => '1']);
$ext = GiftCards::find('ESHOP-GIFT-42');
check('Επαναφόρτιση: άγνωστη κάρτα → μήνυμα· κωδικός χωρίς παύλες / πεζά βρίσκεται· καταχώριση κάρτας e-shop', !$g2['ok'] && !empty($g2['unknown_card'])
    && $g3['ok'] && abs(GiftCards::get((int) $card['id'])['balance'] - 13.2) < 0.001 && $g4['ok'] && $ext && (int) $ext['external'] === 1 && abs($ext['balance'] - 1.1) < 0.001,
    json_encode([$g2, $g3, $g4], JSON_UNESCAPED_UNICODE));
$b1 = $rf(['method' => 'bank', 'amount' => '5', 'iban' => 'gr16 0110 1250 0000 0001 2300 695', 'beneficiary' => 'Ελένη Δ.', 'bank' => 'Πειραιώς']);
$pt = Refunds::pendingTransfers();
check('Τραπεζική μεταφορά: σε αναμονή, στη λίστα μαζικής πληρωμής, το ποσό δεσμεύεται', $b1['ok'] && $b1['status'] === 'pending' && count($pt) === 1
    && $pt[0]['d']['iban'] === 'GR1601101250000000012300695' && abs(Refunds::remaining(Returns::get($id)) - 15.5) < 0.001 && Returns::get($id)['status'] === 'refund');
check('Χωρίς ολοκλήρωση της μεταφοράς δεν ανοίγει ξανά / δεν ακυρώνεται η επιστροφή', Returns::reopen($id) !== null && Returns::cancel($id) !== null);
Refunds::complete($b1['id'], 'TRX-998');
check('«Πληρώθηκε»: αριθμός συναλλαγής, μετρά στα επιστραμμένα', Refunds::get($b1['id'])['status'] === 'done' && Refunds::get($b1['id'])['reference'] === 'TRX-998'
    && abs((float) Returns::get($id)['refunded'] - 28.0) < 0.001 && !Refunds::pendingTransfers());
$i1 = $rf(['method' => 'iris', 'amount' => '1', 'alias' => '']);
$i2 = $rf(['method' => 'iris', 'amount' => '1', 'alias' => '6911111111']);
check('IRIS: χρειάζεται κινητό / ΑΦΜ / IBAN, σε αναμονή, ακύρωση αποδεσμεύει το ποσό', !$i1['ok'] && $i2['ok'] && $i2['status'] === 'pending'
    && Refunds::cancel($i2['id']) === null && Refunds::get($i2['id'])['status'] === 'cancelled' && abs(Refunds::remaining(Returns::get($id)) - 15.5) < 0.001);

// ---------- Πολλοί τρόποι μαζί
$nRf = static fn() => (int) App::db()->value('SELECT COUNT(*) FROM rt_refunds WHERE tenant_id = {T} AND return_id = ?', [$id]);
$n0 = $nRf();
$m1 = Refunds::addMany($id, [['method' => 'giftcard_new', 'amount' => '5'], ['method' => 'bank', 'amount' => '5', 'iban' => 'GR16 0110 1250 0000 0001 2300 696', 'beneficiary' => 'Ε.']]);
$m2 = Refunds::addMany($id, [['method' => 'card', 'amount' => '10', 'now' => '1'], ['method' => 'giftcard_new', 'amount' => '10']]);
$m3 = Refunds::addMany($id, [['method' => 'cash', 'amount' => '6', 'now' => '1'], ['method' => 'cash', 'amount' => '6', 'now' => '1']]);
$m4 = Refunds::addMany($id, [['method' => 'cash', 'amount' => '', 'now' => '1'], ['method' => '', 'amount' => '3']]);
check('Πολλοί τρόποι: λάθος σε έναν → δεν καταχωρίζεται κανένας (με τον τρόπο και τη γραμμή), σύνολο πάνω από το υπόλοιπο, όριο μετρητών αθροιστικά, κενές γραμμές',
    !$m1['ok'] && ($m1['row'] ?? null) === 1 && str_contains($m1['error'], 'IBAN') && !$m2['ok'] && str_contains($m2['error'], '15,50') && !$m3['ok'] && str_contains($m3['error'], 'μετρητών')
    && !$m4['ok'] && $nRf() === $n0 && abs(Refunds::remaining(Returns::get($id)) - 15.5) < 0.001, json_encode([$m1, $m2, $m3, $m4], JSON_UNESCAPED_UNICODE));
$m5 = Refunds::addMany($id, [['method' => 'bank', 'amount' => '4,50', 'iban' => 'GR16 0110 1250 0000 0001 2300 695', 'beneficiary' => 'Ελένη Δ.'], ['method' => 'cash', 'amount' => '2', 'now' => '1'],
    ['method' => 'giftcard_new', 'amount' => '5']]);
$gcM = GiftCards::find((string) Refunds::get((int) $m5['results'][0]['id'])['reference']);
check('Πολλοί τρόποι: gift card + μεταφορά + μετρητά σε μία κίνηση, gift card πρώτη, μπόνους μόνο στην κάρτα, μένουν 4,00',
    $m5['ok'] && count($m5['results']) === 3 && $m5['results'][0]['method'] === 'giftcard_new' && $m5['results'][2]['method'] === 'bank' && $m5['results'][2]['status'] === 'pending'
    && $gcM && abs($gcM['balance'] - 5.5) < 0.001 && abs(Refunds::remaining(Returns::get($id)) - 4.0) < 0.001 && $nRf() === $n0 + 3, json_encode($m5, JSON_UNESCAPED_UNICODE));
// Τα επόμενα tests συνεχίζουν από 15,50: σβήνονται οι δοκιμαστικές κινήσεις
App::db()->run('DELETE FROM rt_refunds WHERE tenant_id = {T} AND id IN (' . \App\Core\Db::in($m5['results']) . ')', array_map(static fn($x) => (int) $x['id'], $m5['results']));
if ($gcM) {
    App::db()->run('DELETE FROM rt_gc_moves WHERE tenant_id = {T} AND card_id = ?', [(int) $gcM['id']]);
    App::db()->run('DELETE FROM rt_giftcards WHERE tenant_id = {T} AND id = ?', [(int) $gcM['id']]);
}
Returns::touch($id);
check('Πολλοί τρόποι: μετά τον καθαρισμό μένουν πάλι 15,50', abs(Refunds::remaining(Returns::get($id)) - 15.5) < 0.001);

// ---------- Πάροχοι API (ψεύτικο HTTP)
$m1 = $rf(['method' => 'viva', 'amount' => '1', 'txn' => '']);
check('Viva χωρίς ρύθμιση API: καταγράφεται χειροκίνητα', $m1['ok'] && json_decode((string) Refunds::get($m1['id'])['details'], true)['manual'] === true && Refunds::get($m1['id'])['status'] === 'pending');
Refunds::complete($m1['id']);
$cfgR = Settings::get('returns');
$cfgR['refunds']['providers'] = ['viva' => ['mode' => 'sandbox', 'merchant_id' => 'm-1', 'api_key' => Crypto::encrypt('k-secret')]];
Settings::set('returns', $cfgR);
Returns::reset();
$http = [];
Providers::$fake = static function (string $method, string $url, array $headers, ?string $body) use (&$http): array {
    $http[] = [$method, $url, $headers];
    if (str_contains($url, 'bad-txn')) {
        return [404, json_encode(['Success' => false, 'ErrorCode' => 404, 'ErrorText' => 'Transaction not found'])];
    }
    if (str_contains($url, 'slow-txn')) {
        throw new ProviderException('Ο πάροχος δεν απάντησε εγκαίρως', true);
    }
    return [200, json_encode(['Success' => true, 'TransactionId' => 'refund-tx-1'])];
};
$v0 = $rf(['method' => 'viva', 'amount' => '1']);
check('Viva με API: χωρίς ID συναλλαγής → μήνυμα', !$v0['ok'] && str_contains($v0['error'], 'ID'));
$v1 = $rf(['method' => 'viva', 'amount' => '2', 'txn' => 'b1a2c3d4-0000-1111-2222-333344445555']);
$req = end($http);
check('Viva με API: DELETE στη συναλλαγή με ποσό σε λεπτά, demo περιβάλλον, Basic auth με το αποκρυπτογραφημένο κλειδί, ολοκληρώνεται', $v1['ok'] && $v1['status'] === 'done'
    && $req[0] === 'DELETE' && str_starts_with($req[1], 'https://demo.vivapayments.com/api/transactions/b1a2c3d4-') && str_ends_with($req[1], '?amount=200')
    && in_array('Authorization: Basic ' . base64_encode('m-1:k-secret'), $req[2], true) && Refunds::get($v1['id'])['provider_ref'] === 'refund-tx-1', json_encode([$v1, $req], JSON_UNESCAPED_UNICODE));
$v2 = $rf(['method' => 'viva', 'amount' => '1', 'txn' => 'bad-txn']);
check('Viva: άρνηση παρόχου → «Απέτυχε» με το μήνυμά του, το ποσό μένει δεσμευμένο μέχρι ακύρωση / νέα αποστολή', !$v2['ok'] && $v2['status'] === 'failed'
    && str_contains($v2['error'], 'Transaction not found') && Refunds::cancel($v2['id']) === null, json_encode($v2, JSON_UNESCAPED_UNICODE));
$n = count($http);
$v3 = $rf(['method' => 'viva', 'amount' => '1', 'txn' => 'slow-txn']);
check('Viva: χωρίς απάντηση → «Προς έλεγχο», δεν ξαναστέλνεται μόνο του, δεν ακυρώνεται πριν τον έλεγχο', !$v3['ok'] && $v3['status'] === 'uncertain'
    && Refunds::cancel($v3['id']) !== null && Refunds::execute($v3['id'])['ok'] === false && count($http) === $n + 1);
Refunds::notDone($v3['id']);
check('«Δεν έγινε»: ξανά διαθέσιμο για αποστολή / ακύρωση', Refunds::get($v3['id'])['status'] === 'failed' && Refunds::cancel($v3['id']) === null);
$nP = count($http);
$http = [];
$cfgR['refunds']['providers']['paypal'] = ['mode' => 'live', 'client_id' => 'cid', 'secret' => Crypto::encrypt('psecret')];
$cfgR['refunds']['on'] = ['paypal' => true];
Settings::set('returns', $cfgR);
Returns::reset();
Providers::$fake = static function (string $method, string $url, array $headers, ?string $body) use (&$http): array {
    $http[] = [$method, $url, $headers, $body];
    if (str_ends_with($url, '/v1/oauth2/token')) {
        return [200, json_encode(['access_token' => 'tok-1'])];
    }
    return [201, json_encode(['id' => 'PPREF-1', 'status' => 'COMPLETED'])];
};
$p1 = $rf(['method' => 'paypal', 'amount' => '1,5', 'txn' => '3C679366HH908993F']);
check('PayPal: token και επιστροφή στο capture με ποσό, live περιβάλλον, μοναδικό κλειδί αιτήματος', $p1['ok'] && count($http) === 2 && $http[0][1] === 'https://api-m.paypal.com/v1/oauth2/token'
    && str_ends_with($http[1][1], '/v2/payments/captures/3C679366HH908993F/refund') && json_decode((string) $http[1][3], true)['amount']['value'] === '1.50'
    && (bool) array_filter($http[1][2], static fn($h) => str_starts_with($h, 'PayPal-Request-Id: softify-')), json_encode($http, JSON_UNESCAPED_UNICODE));
Providers::$fake = static fn() => [401, '{}'];
check('Δοκιμή σύνδεσης παρόχου: λάθος στοιχεία → καθαρό μήνυμα', Providers::test('paypal', Refunds::provider('paypal'))['ok'] === false);
Providers::$fake = null;

// ---------- Έγκριση πάνω από όριο
$cfgR['approve_over'] = 3;
Settings::set('returns', $cfgR);
Returns::reset();
$packRole = $rd->one("SELECT perms FROM roles WHERE tenant_id = {T} AND code = 'packer'");
$rd->run("UPDATE roles SET perms = ? WHERE tenant_id = {T} AND code = 'packer'", [json_encode(array_merge(json_decode((string) $packRole['perms'], true) ?: [], ['returns.run', 'returns.refund']))]);
Auth::resetRoles();
$rtUser('packer1');
$left = Refunds::remaining(Returns::get($id));
$ap = $rf(['method' => 'cash', 'amount' => '4', 'now' => '1']);
$apSelf = Refunds::approve($ap['id']);
check('Έγκριση: πάνω από το όριο ο χρήστης χωρίς δικαίωμα δημιουργεί αίτημα· δεν το εγκρίνει ο ίδιος', $ap['ok'] && $ap['status'] === 'pending' && (int) Refunds::get($ap['id'])['needs_approval'] === 1
    && !$apSelf['ok'] && Refunds::get($ap['id'])['status'] === 'pending' && Returns::counts()['approve'] === 1, json_encode([$ap, $apSelf], JSON_UNESCAPED_UNICODE));
$small = $rf(['method' => 'cash', 'amount' => '1', 'now' => '1']);
check('Έγκριση: κάτω από το όριο ολοκληρώνεται κανονικά', $small['ok'] && $small['status'] === 'done');
$rtUser('admin');
$apOk = Refunds::approve($ap['id']);
check('Έγκριση από άλλον χρήστη: εκτελείται («έγινε τώρα» → μετά «Έγινε»)', $apOk['ok'] && Refunds::get($ap['id'])['approved_by'] && Refunds::get($ap['id'])['status'] === 'pending');
Refunds::complete($ap['id']);
$left = Refunds::remaining(Returns::get($id));
$done = $rf(['method' => 'card', 'amount' => number_format($left, 2, ',', ''), 'now' => '1', 'reference' => 'POS-11']);
$r = Returns::get($id);
check('Όταν επιστραφούν όλα: «Ολοκληρώθηκε», ιστορικό, τίποτα δεν μένει', $done['ok'] && $r['status'] === 'done' && abs((float) $r['refunded'] - 43.5) < 0.001
    && Refunds::remaining($r) === 0.0 && (bool) array_filter(Returns::history($id), static fn($h) => $h['type'] === 'done'), json_encode([$done, $r['refunded']]));

// ---------- SoftOne: πιστωτικό
$rtFake->fail = 'fail';
$e1 = Returns::sendErp($id);
check('SoftOne: αποτυχία → «failed» με μήνυμα, εργασία στο outbox', !$e1['ok'] && Returns::get($id)['erp_status'] === 'failed'
    && (int) $rd->value("SELECT COUNT(*) FROM outbox WHERE tenant_id = {T} AND kind = 'returns' AND status = 'failed'") === 1);
$rtFake->fail = null;
$e2 = Returns::sendErp($id);
$call = end($rtFake->calls);
$ret = $call['data']['SOFTIFY']['RETURN'] ?? [];
check('SoftOne: πιστωτικό με πελάτη, γραμμές (MTRL / QTY / τιμή / διάσταση), αλλαγή και επιστροφές χρημάτων στο SOFTIFY.RETURN', $e2['ok'] && $call['object'] === 'SALDOC'
    && (int) $call['data']['SALDOC'][0]['TRDR'] === 5501 && count($call['data']['ITELINES']) === 2 && (int) $call['data']['ITELINES'][0]['MTRL'] === 8800
    && (int) ($call['data']['ITELINES'][0]['MTRDIM1'] ?? 0) === 2 && $ret['CODE'] === $r['code'] && $ret['ORIGINAL_DOC'] === 'ΤΔΑ-100' && count($ret['EXCHANGE']) === 1
    && $ret['EXCHANGE'][0]['MTRL'] === 880012 && count(array_filter($ret['REFUNDS'], static fn($x) => $x['STATUS'] === 'done')) >= 6
    && Returns::get($id)['erp_status'] === 'done' && Returns::get($id)['erp_doc'] === 'ΠΙΣ-0001', json_encode($call, JSON_UNESCAPED_UNICODE));
check('SoftOne: δεν στέλνεται δεύτερη φορά', !Returns::sendErp($id)['ok'] && count($rtFake->calls) === 2);
check('Payload: δείγμα για τη σελίδα Payloads', isset(Returns::sample()['args']['data']['SOFTIFY']['RETURN']));
$job = $rd->one("SELECT * FROM outbox WHERE tenant_id = {T} AND kind = 'returns' AND status = 'done'");
$id2 = Returns::create(['findoc' => $ro1, 'received' => true]);
Returns::scan($id2, 'RTSKU-M');
$restQ = Returns::returnedQty($ro1, $id2);
check('Δεύτερη επιστροφή της ίδιας παραγγελίας: μετρά όσα επιστράφηκαν ήδη', (float) ($restQ[1] ?? 0) === 1.0 && Returns::scan($id2, 'RTSKU-M')['ok'] === false);
$rd->update('rt_lines', ['reason' => 'not_liked'], 'return_id = ?', [$id2]);
Returns::inspect($id2);
$rtFake->fail = 'uncertain';
Returns::sendErp($id2);
$uj = $rd->one("SELECT * FROM outbox WHERE tenant_id = {T} AND kind = 'returns' AND status = 'uncertain'");
check('SoftOne «προς έλεγχο»: δεν ακυρώνεται η επιστροφή, επίλυση από την Παρακολούθηση', Returns::get($id2)['erp_status'] === 'uncertain' && Returns::cancel($id2) !== null && $uj
    && str_contains(Returns::resolveJob($uj, 'done'), 'καταχωρημένο') && Returns::get($id2)['erp_status'] === 'done');
$rtFake->fail = null;

// ---------- Χωρίς παραγγελία, ακύρωση, αυτόματο SoftOne
$id3 = Returns::create(['customer_name' => 'Πελάτης καταστήματος']);
$sc = Returns::scan($id3, '5200000000028');
check('Χωρίς παραγγελία: «Αναμένεται», το scan προσθέτει το είδος από τον κατάλογο με την τελευταία τιμή', Returns::get($id3)['status'] === 'requested' && $sc['ok']
    && count(Returns::lines($id3)) === 1 && abs((float) Returns::lines($id3)[0]['price'] - 45.0) < 0.001);
Returns::receive($id3);
check('Παραλαβή δέματος και ακύρωση πριν από χρήματα', Returns::get($id3)['status'] === 'received' && Returns::cancel($id3, 'Το κράτησε') === null && Returns::get($id3)['status'] === 'cancelled');
$cfgR['erp'] = ['mode' => 'auto', 'object' => 'SALDOC', 'series' => '7061', 'whouse' => '2', 'damaged_whouse' => '9'];
Settings::set('returns', $cfgR);
Returns::reset();
$id4 = Returns::create(['customer_name' => 'Πελάτης 4', 'received' => true]);
Returns::scan($id4, 'RTSKU-L');
$rd->update('rt_lines', ['reason' => 'small'], 'return_id = ?', [$id4]);
$nc = count($rtFake->calls);
Returns::inspect($id4);
$c4 = end($rtFake->calls);
check('Αυτόματο SoftOne: στέλνεται με την ολοκλήρωση ελέγχου, με σειρά, Α.Χ. και Α.Χ. ελαττωματικών', count($rtFake->calls) === $nc + 1 && (int) $c4['data']['SALDOC'][0]['SERIES'] === 7061
    && (int) $c4['data']['MTRDOC'][0]['WHOUSE'] === 2 && $c4['data']['SOFTIFY']['RETURN']['DAMAGED_WHOUSE'] === 9 && Returns::get($id4)['erp_status'] === 'done');

// ---------- Gift cards
$gc = GiftCards::issue(30, ['customer_name' => 'Δώρο', 'months' => 0]);
$m1 = GiftCards::move((int) $gc['id'], 'redeem', 12.5, 'ΑΠΟΔ-1');
$tooMuch = null;
try {
    GiftCards::move((int) $gc['id'], 'redeem', 50);
} catch (\RuntimeException $e) {
    $tooMuch = $e->getMessage();
}
check('Gift card: έκδοση χωρίς λήξη, χρέωση, όχι πάνω από το υπόλοιπο', $gc['expires_at'] === null && abs($m1['balance'] - 17.5) < 0.001 && $tooMuch !== null && str_contains($tooMuch, '17,50'));
GiftCards::setStatus((int) $gc['id'], true);
$blocked = null;
try {
    GiftCards::move((int) $gc['id'], 'redeem', 1);
} catch (\RuntimeException $e) {
    $blocked = $e->getMessage();
}
GiftCards::setStatus((int) $gc['id'], false);
$rd->update('rt_giftcards', ['expires_at' => date('Y-m-d', strtotime('-1 day'))], 'id = ?', [(int) $gc['id']]);
$expired = null;
try {
    GiftCards::move((int) $gc['id'], 'redeem', 1);
} catch (\RuntimeException $e) {
    $expired = $e->getMessage();
}
$rc = GiftCards::move((int) $gc['id'], 'recharge', 5);
check('Gift card: μπλοκαρισμένη / ληγμένη δεν χρεώνεται· η επαναφόρτιση ανανεώνει τη λήξη', $blocked !== null && $expired !== null && GiftCards::find($gc['code'])['state'] === 'active'
    && abs($rc['balance'] - 22.5) < 0.001 && $rc['expires_at'] >= date('Y-m-d'));
$adj = GiftCards::move((int) $gc['id'], 'adjust', -2.5, null, 'Διόρθωση');
$z = GiftCards::move((int) $gc['id'], 'cancel', 0);
check('Gift card: διόρθωση ± και μηδενισμός, κινήσεις με υπόλοιπο μετά', abs($adj['balance'] - 20.0) < 0.001 && $z['balance'] === 0.0 && $z['state'] === 'empty'
    && count(GiftCards::moves((int) $gc['id'])) === 5 && (float) GiftCards::moves((int) $gc['id'])[0]['balance_after'] === 0.0);
$st = GiftCards::stats();
check('Gift cards: λίστα ανά κατάσταση και σύνολα', in_array($card['code'], array_column(GiftCards::list(['state' => 'active']), 'code'), true)
    && in_array($gc['code'], array_column(GiftCards::list(['state' => 'empty']), 'code'), true) && in_array($gc['code'], array_column(GiftCards::list(['q' => substr($gc['code'], 3, 4), 'state' => 'all']), 'code'), true)
    && $st['balance'] >= 13.2 && $st['issued30'] > 0);

// ---------- Λίστα, αναφορές
check('Λίστα: καρτέλες, αναζήτηση, τρόπος, είδος', in_array($id, array_column(Returns::list(['tab' => 'done']), 'id'))
    && !in_array($id, array_column(Returns::list(['tab' => 'active']), 'id')) && in_array($id, array_column(Returns::list(['tab' => 'all', 'q' => 'RT-ORD-1']), 'id'))
    && in_array($id, array_column(Returns::list(['tab' => 'all', 'method' => 'giftcard_new']), 'id')) && !in_array($id, array_column(Returns::list(['tab' => 'all', 'method' => 'stripe']), 'id'))
    && in_array($id, array_column(Returns::list(['tab' => 'all', 'kind' => 'exchange']), 'id')) && in_array($id3, array_column(Returns::list(['tab' => 'cancelled']), 'id'))
    && in_array('viva', Returns::list(['tab' => 'all', 'q' => $r['code']])[0]['methods'], true));
$rep = Returns::report(date('Y-m-d', strtotime('-1 day')), date('Y-m-d'));
$repReasons = array_column($rep['reasons'], 'q', 'reason');
$repModels = array_column($rep['models'], null, 'model');
check('Αναφορές: σύνοψη, λόγοι, τρόποι, είδη (μοντέλα) με ποσοστό, μεγέθη', (int) $rep['sum']['n'] >= 3 && (float) ($repReasons['small'] ?? 0) >= 2
    && in_array('giftcard_new', array_column($rep['methods'], 'method'), true) && isset($repModels['RTMOD']) && (float) $repModels['RTMOD']['q'] >= 3
    && in_array('M', array_column($rep['sizes'], 'size'), true) && $rep['daily'], json_encode($rep['sum'], JSON_UNESCAPED_UNICODE));

// ---------- Σελίδες
$C = new \Modules\Returns\Controller();
$_SERVER['REQUEST_URI'] = '/m/returns';
$_GET = ['tab' => 'all'];
$hi = $C->index();
$_GET = [];
$_SERVER['REQUEST_URI'] = '/m/returns/' . $id;
$hs = $C->show((string) $id);
$_SERVER['REQUEST_URI'] = '/m/returns/' . $id2;
$hs2 = $C->show((string) $id2);
$_SERVER['REQUEST_URI'] = '/m/returns/reports';
$hr = $C->reports();
$_SERVER['REQUEST_URI'] = '/m/returns/setup';
$hset = $C->setup();
$_SERVER['REQUEST_URI'] = '/m/returns/giftcards';
$hg = $C->giftcards();
$_SERVER['REQUEST_URI'] = '/m/returns/giftcards/' . $card['id'];
$hg1 = $C->giftcard((string) $card['id']);
$_SERVER['REQUEST_URI'] = '/m/returns/new';
$hn = $C->create();
check('Σελίδες: λίστα, επιστροφή, αναφορές, ρυθμίσεις, gift cards, νέα επιστροφή', str_contains($hi, $r['code']) && str_contains($hi, 'rt-kpis')
    && str_contains($hs, 'rt-refs') && str_contains($hs, 'GR16 0110') && str_contains($hs, 'Επιστράφηκαν όλα') && str_contains($hs, 'ΠΙΣ-0001')
    && str_contains($hs2, 'data-rt-pay') && str_contains($hs2, 'όπως πληρώθηκε') && str_contains($hr, 'RTMOD') && str_contains($hset, 'prov[viva][mode]')
    && !str_contains($hset, 'k-secret') && !str_contains($hset, Crypto::encrypt('k-secret')) && str_contains($hg, $card['code']) && str_contains($hg1, 'Επαναφόρτιση')
    && str_contains($hn, 'data-rt-q'));

// Ρυθμίσεις: τα μυστικά μένουν όταν το πεδίο είναι κενό, σβήνουν με «Διαγραφή»
$_POST = ['window_days' => '14', 'fee' => '2,5', 'shipping' => '3', 'approve_over' => '0', 'cash_max' => '500', 'reasons' => [['code' => 'small', 'label' => 'Μικρό', 'fault' => 'customer'], ['label' => 'Χάλασε', 'fault' => 'shop']],
    'm' => ['cash' => ['on' => '1', 'label' => 'Ταμείο'], 'viva' => ['on' => '1', 'label' => 'Viva Wallet'], 'bank' => ['label' => 'Τραπεζική μεταφορά']],
    'custom' => [['label' => 'Revolut', 'desc' => 'Στο Revolut του πελάτη', 'transfer' => '1']], 'map' => [['match' => 'Viva', 'method' => 'viva']],
    'prov' => ['viva' => ['mode' => 'live', 'merchant_id' => 'm-2', 'api_key' => ''], 'paypal' => ['mode' => 'sandbox', 'client_id' => 'cid', 'secret' => '', 'clear_secret' => '1']],
    'gc_prefix' => 'gf', 'gc_months' => '6', 'gc_bonus' => '5', 'txn_field' => 'viva_txn', 'erp_mode' => 'manual', 'erp_object' => 'saldoc', 'order' => 'viva,cash'];
\Modules\Returns\Controller::storeSetup($_POST);
$_POST = [];
Returns::reset();
$rc2 = Returns::config();
$rr = Refunds::config();
check('Ρυθμίσεις: αποθήκευση γενικών, λόγων, τρόπων (ετικέτα, ενεργοί, δικός σας, σειρά), αντιστοίχισης, gift card, SoftOne', $rc2['window_days'] === 14 && abs($rc2['fee'] - 2.5) < 0.001
    && isset($rc2['reasons']['small']) && count($rc2['reasons']) === 2 && $rr['methods']['cash']['label'] === 'Ταμείο' && !$rr['methods']['bank']['on']
    && isset($rr['methods']['x_revolut']) && $rr['methods']['x_revolut']['kind'] === 'transfer' && array_key_first($rr['methods']) === 'viva'
    && $rr['giftcard']['prefix'] === 'GF' && $rr['giftcard']['months'] === 6 && $rc2['erp']['object'] === 'SALDOC', json_encode([$rc2, array_keys($rr['methods'])], JSON_UNESCAPED_UNICODE));
check('Ρυθμίσεις: κενό μυστικό κρατά το αποθηκευμένο, «Διαγραφή» το σβήνει· ποτέ σε καθαρό κείμενο', Refunds::secret($rr['providers']['viva']['api_key']) === 'k-secret'
    && $rr['providers']['viva']['merchant_id'] === 'm-2' && $rr['providers']['paypal']['secret'] === '' && Refunds::provider('paypal') === null
    && !str_contains((string) json_encode(Settings::get('returns')), 'k-secret')
    && !str_contains((string) json_encode((new ReflectionProperty(\App\Core\Audit::class, 'settingChanges'))->getValue()['returns'] ?? []), 'v1:'));

// Δικαιώματα σελίδων: picker χωρίς πρόσβαση
$rtUser('picker1');
$denied = false;
try {
    $C->index();
} catch (\Throwable $e) {
    $denied = true;
}
check('Δικαιώματα: χωρίς returns.run / returns.refund δεν ανοίγει η λίστα, ούτε φαίνεται στο μενού', $denied && !Menu_allowed_rt('returns'));
$rtUser('admin');

// ---------- Εισπράξεις & POS μέσω Wrapp, σύνδεσμοι Viva / IRIS / PayPal (ψεύτικο HTTP)
$cfgP = Settings::get('returns');
$cfgP['refunds']['on'] = ['pos' => true, 'iris' => true, 'cash' => true, 'viva' => true];
$cfgP['refunds']['providers'] = [
    'wrapp' => ['mode' => 'sandbox', 'api_key' => Crypto::encrypt('w-key'), 'user' => 'shop@example.test', 'book_sale' => 'book-111', 'book_credit' => 'book-114', 'vat' => '24', 'class_cat' => '', 'class_type' => '',
        'devices' => [['id' => 'dev-1', 'name' => 'Ταμείο 1', 'terminal_id' => '160000001']]],
    'viva' => ['mode' => 'sandbox', 'merchant_id' => 'm-1', 'api_key' => Crypto::encrypt('k-secret'), 'client_id' => 'sc-id', 'client_secret' => Crypto::encrypt('sc-secret'), 'source_code' => '1234'],
    'paypal' => ['mode' => 'sandbox', 'client_id' => 'cid', 'secret' => Crypto::encrypt('psecret')],
];
$cfgP['hooks'] = str_repeat('ab', 16);
Settings::set('returns', $cfgP);
Returns::reset();
$http = [];
$wrappInv = [];   // id => απάντηση GET
Providers::$fake = static function (string $method, string $url, array $headers, ?string $body) use (&$http, &$wrappInv): array {
    $http[] = [$method, $url, $headers, $body];
    $j = $body ? (json_decode($body, true) ?: []) : [];
    return match (true) {
        str_ends_with($url, 'staging.wrapp.ai/api/v1/login') => ($j['api_key'] ?? '') === 'w-key' && ($j['email'] ?? '') === 'shop@example.test'
            ? [200, json_encode(['data' => ['type' => 'jwt', 'attributes' => ['jwt' => 'jwt-1']]])] : [403, '{"errors":[{"title":"Forbidden"}]}'],
        str_ends_with($url, '/pos_devices') => [200, json_encode([['id' => 'dev-1', 'name' => 'Ταμείο 1', 'terminal_id' => '160000001', 'merchant_id' => null], ['id' => 'dev-2', 'name' => 'Ταμείο 2', 'terminal_id' => '160000002']])],
        $method === 'POST' && str_ends_with($url, '/api/v1/invoices') => [200, json_encode(['id' => 'inv-' . $j['invoice_type_code'] . '-' . count($http), 'my_data_mark' => null, 'card_type' => null])],
        $method === 'GET' && str_contains($url, '/api/v1/invoices/') => [200, json_encode($wrappInv[basename($url)] ?? ['id' => basename($url)])],
        str_contains($url, '/abort_session') => [200, '{"message":"Session aborted successfully"}'],
        str_ends_with($url, '/connect/token') => [200, '{"access_token":"viva-tok","expires_in":3600}'],
        str_ends_with($url, '/checkout/v2/orders') => [200, '{"orderCode":7271532565172601}'],
        str_contains($url, '/api/transactions?ordercode=7271532565172601') => [200, json_encode(['Transactions' => [['StatusId' => 'F', 'TransactionId' => 'viva-tx-9', 'Amount' => 12.5, 'TransactionTypeId' => 60]]])],
        str_contains($url, '/api/messages/config/token') => [200, '{"Key":"hook-key-1"}'],
        $method === 'DELETE' && str_contains($url, '/api/transactions/') => [200, json_encode(['Success' => true, 'TransactionId' => 'iris-refund-1'])],
        str_ends_with($url, '/v1/oauth2/token') => [200, '{"access_token":"pp-tok"}'],
        $method === 'POST' && str_ends_with($url, '/v2/checkout/orders') => [201, json_encode(['id' => 'PP-ORDER-1', 'status' => 'PAYER_ACTION_REQUIRED', 'links' => [['rel' => 'payer-action', 'href' => 'https://www.sandbox.paypal.com/checkoutnow?token=PP-ORDER-1']]])],
        $method === 'GET' && str_ends_with($url, '/v2/checkout/orders/PP-ORDER-1') => [200, '{"id":"PP-ORDER-1","status":"APPROVED"}'],
        str_ends_with($url, '/v2/checkout/orders/PP-ORDER-1/capture') => [201, json_encode(['id' => 'PP-ORDER-1', 'status' => 'COMPLETED', 'purchase_units' => [['payments' => ['captures' => [['id' => 'CAP-77', 'status' => 'COMPLETED']]]]]])],
        default => [404, '{}'],
    };
};
$pm = Payments::methods();
check('Εισπράξεις: τρόποι έτοιμοι με τους παρόχους (POS με βιβλίο και τερματικό, Viva με Smart Checkout, PayPal)', $pm['pos']['ready'] && $pm['viva']['ready'] && $pm['iris']['ready'] && $pm['paypal']['ready'] && $pm['cash']['ready']);
// Χρέωση στο τερματικό
$p1 = Payments::create(['method' => 'pos', 'amount' => '24,80', 'title' => 'Αγορά gift card', 'device' => 'dev-1', 'name' => 'Ελένη Δ.']);
$inv = array_values(array_filter($http, static fn($h) => $h[0] === 'POST' && str_ends_with($h[1], '/invoices')));
$ib = json_decode((string) ($inv[0][3] ?? '{}'), true);
check('POS (Wrapp): απόδειξη 11.1 με κάρτα και τερματικό, σύνολα με ΦΠΑ 24%, Bearer JWT, περιμένει την κάρτα', $p1['ok'] && $p1['status'] === 'waiting'
    && ($ib['invoice_type_code'] ?? '') === '11.1' && $ib['payment_method_type'] === 3 && $ib['pos_device_id'] === 'dev-1' && $ib['billing_book_id'] === 'book-111'
    && abs($ib['net_total_amount'] - 20.0) < 0.001 && abs($ib['vat_total_amount'] - 4.8) < 0.001 && abs($ib['payable_total_amount'] - 24.8) < 0.001
    && $ib['invoice_lines'][0]['vat_rate'] === 24 && $ib['counterpart']['name'] === 'Ελένη Δ.' && in_array('Authorization: Bearer jwt-1', $inv[0][2], true)
    && str_starts_with($ib['external_id'], 'softify-'), json_encode([$p1, $ib], JSON_UNESCAPED_UNICODE));
$pRow = Payments::get($p1['id']);
$wrappInv[$pRow['provider_ref']] = ['id' => $pRow['provider_ref']];
$c1 = Payments::poll($p1['id']);
$wrappInv[$pRow['provider_ref']] = ['id' => $pRow['provider_ref'], 'card_type' => 'VISA', 'card_number' => 'XXXX-XXXX-XXXX-1234', 'transaction_id' => 'sig-1', 'my_data_mark' => '400001', 'wrapp_invoice_url' => 'https://wrapp.ai/i/1'];
$c2 = Payments::poll($p1['id']);
$pd = json_decode((string) Payments::get($p1['id'])['details'], true);
check('POS: «Έλεγχος» → αναμονή μέχρι την κάρτα, μετά «Πληρώθηκε» με κάρτα, ΜΑΡΚ και απόδειξη', $c1['status'] === 'waiting' && $c2['status'] === 'done'
    && Payments::get($p1['id'])['status'] === 'done' && $pd['card'] === 'VISA XXXX-XXXX-XXXX-1234' && $pd['mark'] === '400001' && $pd['receipt'] === 'https://wrapp.ai/i/1', json_encode([$c1, $c2, $pd], JSON_UNESCAPED_UNICODE));
$p0 = Payments::create(['method' => 'pos', 'amount' => '5', 'device' => 'dev-9']);
$px = Payments::create(['method' => 'cash', 'amount' => '0']);
check('Εισπράξεις: άγνωστο τερματικό, μηδενικό ποσό → μήνυμα', !$p0['ok'] && str_contains($p0['error'], 'τερματικό') && !$px['ok']);
// Webhook Wrapp
$p2 = Payments::create(['method' => 'pos', 'amount' => '10', 'device' => 'dev-1']);
$ref2 = (string) Payments::get($p2['id'])['provider_ref'];
$raw = json_encode(['id' => $ref2, 'card_type' => 'MASTERCARD', 'card_number' => 'XXXX-0001', 'transaction_id' => 'sig-2']);
$wp = Refunds::provider('wrapp');
check('Webhook Wrapp: υπογραφή HMAC-SHA256 με το API key· λάθος υπογραφή απορρίπτεται', Wrapp::verify($wp, $raw, hash_hmac('sha256', $raw, 'w-key')) && !Wrapp::verify($wp, $raw, hash_hmac('sha256', $raw, 'other')) && !Wrapp::verify($wp, $raw, ''));
$p3 = Payments::create(['method' => 'pos', 'amount' => '3', 'device' => 'dev-1']);
$h1 = Payments::wrappHook('issued-invoice', json_decode($raw, true));
$h2 = Payments::wrappHook('pos-payment', ['errors' => 'Η συναλλαγή ακυρώθηκε από τον χρήστη (1000)', 'invoice_id' => (string) Payments::get($p3['id'])['provider_ref']]);
$h3 = Payments::wrappHook('issued-invoice', ['id' => 'άγνωστο']);
check('Webhook Wrapp: issued-invoice → πληρώθηκε· pos-payment → απέτυχε με το μήνυμα του τερματικού· άγνωστο αγνοείται', $h1 === 'done' && Payments::get($p2['id'])['status'] === 'done'
    && $h2 === 'failed' && Payments::get($p3['id'])['status'] === 'failed' && str_contains((string) Payments::get($p3['id'])['error'], '(1000)') && $h3 === 'unknown');
$p4 = Payments::create(['method' => 'pos', 'amount' => '4', 'device' => 'dev-1']);
check('Ακύρωση είσπραξης στο τερματικό: abort_session στο Wrapp', Payments::cancel($p4['id']) === null && Payments::get($p4['id'])['status'] === 'cancelled'
    && str_contains(end($http)[1], '/pos_sessions/') && Payments::cancel($p1['id']) !== null);
// Σύνδεσμος Viva / IRIS
$http = [];
$p5 = Payments::create(['method' => 'iris', 'amount' => '12,50', 'title' => 'Διαφορά', 'email' => 'eleni@example.test', 'phone' => '6911111111']);
$ob = json_decode((string) ($http[1][3] ?? '{}'), true);
check('IRIS (Viva): token Smart Checkout (demo), παραγγελία σε λεπτά με πηγή πληρωμών, σύνδεσμος με IRIS προεπιλεγμένο', $p5['ok'] && $p5['status'] === 'waiting'
    && $http[0][1] === 'https://demo-accounts.vivapayments.com/connect/token' && in_array('Authorization: Basic ' . base64_encode('sc-id:sc-secret'), $http[0][2], true)
    && $http[1][1] === 'https://demo-api.vivapayments.com/checkout/v2/orders' && $ob['amount'] === 1250 && $ob['sourceCode'] === '1234' && $ob['customer']['email'] === 'eleni@example.test'
    && $p5['url'] === 'https://demo.vivapayments.com/web2?ref=7271532565172601&paymentMethod=29', json_encode([$p5, $ob], JSON_UNESCAPED_UNICODE));
check('Viva: κλειδί επαλήθευσης webhook', Providers::vivaHookKey(Refunds::provider('viva')) === 'hook-key-1');
$vh = Payments::vivaHook(['EventTypeId' => 1796, 'EventData' => ['OrderCode' => 7271532565172601, 'TransactionId' => 'viva-tx-9', 'StatusId' => 'F']]);
$p5r = Payments::get($p5['id']);
check('Webhook Viva 1796: επιβεβαίωση με το API (όχι με το σώμα) → πληρώθηκε με IRIS, συναλλαγή αποθηκευμένη', $vh === 'done' && $p5r['status'] === 'done' && $p5r['txn'] === 'viva-tx-9'
    && Payments::vivaHook(['EventTypeId' => 1796, 'EventData' => ['OrderCode' => 1]]) === 'unknown' && Payments::vivaHook(['EventTypeId' => 1797]) === 'ignored', json_encode($p5r, JSON_UNESCAPED_UNICODE));
// PayPal
$http = [];
$p6 = Payments::create(['method' => 'paypal', 'amount' => '30']);
$pb = json_decode((string) ($http[1][3] ?? '{}'), true);
$tok6 = (string) Payments::get($p6['id'])['token'];
check('PayPal: παραγγελία CAPTURE με επιστροφή στη δημόσια διεύθυνση της εφαρμογής, σύνδεσμος έγκρισης', $p6['ok'] && $p6['url'] === 'https://www.sandbox.paypal.com/checkoutnow?token=PP-ORDER-1'
    && $pb['intent'] === 'CAPTURE' && $pb['purchase_units'][0]['amount']['value'] === '30.00' && str_contains($pb['payment_source']['paypal']['experience_context']['return_url'], '/hooks/returns/' . \App\Core\Tenant::id() . '.' . str_repeat('ab', 16) . '/paypal/' . $tok6),
    json_encode([$p6, $pb], JSON_UNESCAPED_UNICODE));
$c6 = Payments::poll($p6['id']);
check('PayPal: εγκεκριμένη → capture → πληρώθηκε με capture ID (για μελλοντική επιστροφή)', $c6['status'] === 'done' && Payments::get($p6['id'])['txn'] === 'CAP-77' && str_ends_with($http[count($http) - 1][1], '/capture'));
check('Δημόσιο κλειδί: σωστό → εταιρεία· λάθος → όχι', Payments::auth(\App\Core\Tenant::id() . '.' . str_repeat('ab', 16)) && !Payments::auth(\App\Core\Tenant::id() . '.' . str_repeat('cd', 16)) && !Payments::auth('x'));
// Επιστροφή με αλλαγή: ο πελάτης χρωστά
$owId = $rd->insert('rt_returns', ['code' => 'RT-PAYT', 'status' => 'done', 'due' => -15, 'customer_name' => 'Πελάτης Αλλαγής', 'email' => 'a@example.test', 'created_at' => now()]);
$ow = Returns::get($owId);
$q1 = Payments::create(['method' => 'cash', 'amount' => '20', 'return_id' => $owId]);
$q2 = Payments::create(['method' => 'cash', 'amount' => '10', 'return_id' => $owId]);
$q3 = Payments::create(['method' => 'viva', 'amount' => '5', 'return_id' => $owId]);
check('Διαφορά αλλαγής: χρωστά 15 €, όχι παραπάνω· μετρητά αμέσως, σύνδεσμος δεσμεύει το υπόλοιπο', Payments::owed($ow) === 0.0 && !$q1['ok'] && str_contains($q1['error'], '15,00')
    && $q2['ok'] && $q2['status'] === 'done' && $q3['ok'] && Payments::owed(Returns::get($owId)) === 0.0 && count(Payments::forReturn($owId)) === 2
    && str_contains(implode(' ', array_column(Returns::history($owId), 'text')), 'Είσπραξη'), json_encode([$q1, $q2, $q3], JSON_UNESCAPED_UNICODE));
// Επιστροφή χρημάτων στο τερματικό και IRIS μέσω Viva
$rfId = $rd->insert('rt_returns', ['code' => 'RT-POSR', 'status' => 'refund', 'due' => 40, 'customer_name' => 'Πελάτης POS', 'created_at' => now()]);
$http = [];
$e1 = Refunds::add($rfId, ['method' => 'pos', 'amount' => '25', 'device' => 'dev-1']);
$cb = json_decode((string) (array_values(array_filter($http, static fn($h) => $h[0] === 'POST' && str_ends_with($h[1], '/invoices')))[0][3] ?? '{}'), true);
$e1r = Refunds::get($e1['id']);
check('Επιστροφή στο POS (Wrapp): πιστωτικό 11.4 με aade_preloaded στο τερματικό, «σε εξέλιξη» και δεσμεύει το ποσό', $e1['ok'] && $e1['status'] === 'sending'
    && $cb['invoice_type_code'] === '11.4' && $cb['aade_preloaded'] === true && $cb['billing_book_id'] === 'book-114' && $cb['pos_device_id'] === 'dev-1'
    && $e1r['status'] === 'sending' && $e1r['provider_ref'] !== '' && abs(Refunds::remaining(Returns::get($rfId)) - 15.0) < 0.001, json_encode([$e1, $cb], JSON_UNESCAPED_UNICODE));
$wrappInv[$e1r['provider_ref']] = ['id' => $e1r['provider_ref'], 'card_type' => 'VISA', 'card_number' => 'XXXX-9999', 'my_data_mark' => '400002'];
$e1p = Refunds::poll($e1['id']);
check('Επιστροφή στο POS: «Έλεγχος» → έγινε με την κάρτα', $e1p['ok'] && Refunds::get($e1['id'])['status'] === 'done' && str_contains((string) Refunds::get($e1['id'])['reference'], 'XXXX-9999')
    && abs((float) Returns::get($rfId)['refunded'] - 25.0) < 0.001);
$e2 = Refunds::add($rfId, ['method' => 'pos', 'amount' => '5', 'device' => 'dev-1']);
Payments::wrappHook('pos-payment', ['errors' => 'Δεν βάλθηκε κάρτα', 'invoice_id' => (string) Refunds::get($e2['id'])['provider_ref']]);
check('Επιστροφή στο POS: αποτυχία στο τερματικό (webhook) → «Απέτυχε», ακυρώνεται και αποδεσμεύει το ποσό', Refunds::get($e2['id'])['status'] === 'failed'
    && Refunds::cancel($e2['id']) === null && abs(Refunds::remaining(Returns::get($rfId)) - 15.0) < 0.001);
$e3 = Refunds::add($rfId, ['method' => 'iris', 'amount' => '15', 'txn' => 'iris-tx-1']);
check('IRIS μέσω Viva: με ID συναλλαγής IRIS → επιστροφή στη συναλλαγή με το API της Viva → ολοκληρώθηκε η επιστροφή', $e3['ok'] && $e3['status'] === 'done'
    && str_contains(end($http)[1], '/api/transactions/iris-tx-1?amount=1500') && Returns::get($rfId)['status'] === 'done', json_encode($e3, JSON_UNESCAPED_UNICODE));
$_SERVER['REQUEST_URI'] = '/m/returns/payments';
$_GET = ['new' => (string) $p5['id']];
$hp = $C->payments();
$_GET = [];
$_SERVER['REQUEST_URI'] = '/m/returns/' . $owId;
$hpo = $C->show((string) $owId);
$_SERVER['REQUEST_URI'] = '/m/returns/' . $rfId;
$hpr = $C->show((string) $rfId);
$_SERVER['REQUEST_URI'] = '/m/returns/setup';
$hps = $C->setup();
check('Σελίδες εισπράξεων: λίστα με κωδικό και τρόπους, είσπραξη στην αλλαγή, POS στην επιστροφή, Wrapp και webhooks στις ρυθμίσεις χωρίς μυστικά', str_contains($hp, 'ΕΙΣ-') && str_contains($hp, 'data-rt-payf') && str_contains($hp, 'Ταμείο 1')
    && str_contains($hpo, 'id="pay"') && str_contains($hpo, 'Καλύφθηκε') && str_contains($hpr, 'τερματικό Ταμείο 1') && str_contains($hpr, 'μέσω Viva')
    && str_contains($hps, 'prov[wrapp][api_key]') && str_contains($hps, '/hooks/returns/') && str_contains($hps, '160000001') && !str_contains($hps, 'w-key') && !str_contains($hps, 'sc-secret'),
    json_encode([substr(strip_tags($hpr), 0, 0)], JSON_UNESCAPED_UNICODE));
$rh = new \App\Core\Router();
$rh->hook('/hooks/t/{key}', static fn(string $key) => 'hooked-' . $key);
$rh->post('/plain-public', static fn() => 'plain', null, true);
$postPrev = $_POST;
$_POST = [];
$hk = $rh->dispatch('POST', '/hooks/t/abc');
$csrf = 0;
try { $rh->dispatch('POST', '/plain-public'); } catch (\App\Core\HttpError $e) { $csrf = $e->getCode() ?: 419; }
$_POST = $postPrev;
check('Router: webhook δεχεται POST χωρίς CSRF (έχει δικό του κλειδί), οι υπόλοιπες δημόσιες POST όχι', $hk === 'hooked-abc' && $csrf !== 0);
// ---------- Κλείσιμο ταμείου
check('Κλείσιμο: ποσά με κόμμα, τελεία χιλιάδων ή δεκαδικών', Closing::num('1.234,50') === 1234.5 && Closing::num('1234.5') === 1234.5 && Closing::num('1.250') === 1250.0
    && Closing::num('12,3 €') === 12.3 && Closing::num('') === null && is_nan(Closing::num('abc')) && Closing::valid('2026-02-28') && !Closing::valid('2026-02-30') && !Closing::valid('x'));
$cd = '2026-01-15';
$rd->run("DELETE FROM rt_closes WHERE tenant_id = {T}");
$clRet = $rd->insert('rt_returns', ['code' => 'RT-CLOSE', 'status' => 'done', 'due' => 50, 'customer_name' => 'Πελάτης Ταμείου', 'created_at' => $cd . ' 09:00:00']);
$ccUid = \App\Core\Auth::id();
$ccPay = static fn(string $m, float $a, string $at, array $d = [], string $st = 'done') => $rd->insert('rt_payments', ['method' => $m, 'amount' => $a, 'status' => $st, 'token' => bin2hex(random_bytes(8)),
    'details' => json_encode($d, JSON_UNESCAPED_UNICODE), 'created_by' => $ccUid, 'created_at' => $at, 'done_by' => $st === 'done' ? $ccUid : null, 'done_at' => $st === 'done' ? $at : null, 'title' => 'Δοκιμή']);
$ccRef = static fn(string $m, float $a, string $at, array $d = [], string $st = 'done') => $rd->insert('rt_refunds', ['return_id' => $clRet, 'method' => $m, 'amount' => $a, 'status' => $st,
    'details' => json_encode($d, JSON_UNESCAPED_UNICODE), 'created_by' => $ccUid, 'created_at' => $at, 'done_by' => $st === 'done' ? $ccUid : null, 'done_at' => $st === 'done' ? $at : null]);
$ccPay('cash', 100, $cd . ' 10:00:00');
$ccPay('cash', 20.5, $cd . ' 11:00:00');
$ccPay('pos', 80, $cd . ' 12:00:00', ['device_name' => 'Ταμείο 1', 'card' => 'VISA 1234', 'mark' => '400100']);
$ccPay('pos', 40, $cd . ' 12:30:00', ['device_name' => 'Ταμείο 2']);
$ccPay('iris', 15, $cd . ' 13:00:00');
$ccPay('cash', 999, '2026-01-14 23:59:59');
$ccPay('cash', 999, '2026-01-16 00:00:00');
$ccPay('viva', 30, $cd . ' 14:00:00', [], 'waiting');
$ccRef('cash', 25, $cd . ' 15:00:00');
$ccRef('pos', 10, $cd . ' 15:30:00', ['device_name' => 'Ταμείο 1']);
$ccRef('bank', 60, $cd . ' 16:00:00', ['iban' => 'GR16']);
$ccRef('giftcard_new', 35, $cd . ' 16:30:00');
$ccRef('paypal', 12, $cd . ' 17:00:00', [], 'uncertain');
$ccDay = Closing::day($cd);
$ccCh = $ccDay['channels'];
check('Κλείσιμο: σύνολα ημέρας ανά ομάδα (μόνο ολοκληρωμένες, μόνο της ημέρας), μετρητά, τερματικά, χρήστες, εκκρεμότητες', abs($ccDay['totals']['in'] - 255.5) < 0.001 && abs($ccDay['totals']['out'] - 130) < 0.001
    && $ccDay['totals']['n'] === 9 && $ccCh['cash']['in'] === 120.5 && $ccCh['cash']['out'] === 25.0 && $ccCh['pos']['in'] === 120.0 && $ccCh['pos']['out'] === 10.0 && $ccCh['online']['in'] === 15.0
    && $ccCh['bank']['out'] === 60.0 && $ccCh['giftcard']['out'] === 35.0 && $ccDay['devices']['Ταμείο 1'] === ['in' => 80.0, 'out' => 10.0, 'n' => 2] && $ccDay['devices']['Ταμείο 2']['in'] === 40.0
    && count($ccDay['pending']['payments']) >= 1 && count($ccDay['pending']['refunds']) >= 1 && array_sum(array_column($ccDay['users'], 'n')) === 9
    && abs(array_sum(array_column($ccDay['users'], 'cash')) - 95.5) < 0.001, json_encode([$ccDay['totals'], $ccDay['channels']['cash'], $ccDay['devices']], JSON_UNESCAPED_UNICODE));
$cl0 = Closing::close($cd, ['opening' => '50', 'counted' => '140']);
$cl1 = Closing::close($cd, ['opening' => '50', 'counted' => '', 'deposit' => '']);
$cl2 = Closing::close($cd, ['opening' => '50', 'counted' => '145,50', 'deposit' => '200']);
check('Κλείσιμο: διαφορά χωρίς αιτιολογία, χωρίς καταμέτρηση, κατάθεση πάνω από τα μετρητά → μήνυμα', !$cl0['ok'] && str_contains($cl0['error'], 'αιτιολογία') && str_contains($cl0['error'], '5,50')
    && !$cl1['ok'] && !$cl2['ok'] && Closing::get($cd) === null, json_encode([$dl0 ?? null, $cl0, $cl1, $cl2], JSON_UNESCAPED_UNICODE));
$k1 = md5('Ταμείο 1');
$cl3 = Closing::close($cd, ['opening' => '50', 'counted' => '145,50', 'deposit' => '100', 'devices' => [$k1 => '69']]);
$c3 = Closing::get($cd);
check('Κλείσιμο: αρχή 50 + 120,50 − 25 = 145,50 συμφωνεί, κατάθεση 100 → μένουν 45,50· batch τερματικού με διαφορά −1', $cl3['ok'] && $c3['status'] === 'closed'
    && (float) $c3['cash_expected'] === 145.5 && (float) $c3['cash_diff'] === 0.0 && (float) $c3['carry'] === 45.5 && (float) $c3['pos_diff'] === -1.0
    && (float) $c3['data']['devices']['Ταμείο 1']['diff'] === -1.0 && $c3['data']['devices']['Ταμείο 2']['batch'] === null && Closing::opening('2026-01-16') === 45.5 && Closing::opening($cd) === 0.0
    && !Closing::close($cd, ['counted' => '1'])['ok'] && Closing::drift($c3, $ccDay) === null, json_encode([$cl3, $c3], JSON_UNESCAPED_UNICODE));
$ccPay('cash', 5, $cd . ' 18:00:00');
$ccDrift = Closing::drift(Closing::get($cd), Closing::day($cd));
$ccRo0 = Closing::reopen($cd, '');
$ccRo1 = Closing::reopen($cd, 'Ξεχάστηκε είσπραξη');
$cl4 = Closing::close($cd, ['counted' => '149', 'note' => 'Έλειπαν 1,50 από ρέστα']);
$c4 = Closing::get($cd);
check('Κλείσιμο: αλλαγή μετά το κλείσιμο φαίνεται· άνοιγμα ξανά με αιτιολογία· νέο κλείσιμο με διαφορά και σημείωση (αρχή από το προηγούμενο = 0)', $ccDrift !== null && !$ccRo0['ok'] && $ccRo1['ok']
    && $cl4['ok'] && (float) $c4['opening'] === 0.0 && (float) $c4['cash_expected'] === 100.5 && (float) $c4['cash_diff'] === 48.5 && str_contains((string) $c4['note'], 'Ξεχάστηκε')
    && count(array_filter(Closing::recent(), static fn($x) => $x['day'] === $cd)) === 1 && Closing::close('2999-01-01', ['counted' => '1'])['ok'] === false, json_encode([$cl4, $c4], JSON_UNESCAPED_UNICODE));
$_SERVER['REQUEST_URI'] = '/m/returns/close';
$_GET = ['day' => $cd];
$hc = $C->cashClose();
$_GET = ['day' => '2026-01-16'];
$hc2 = $C->cashClose();
$_GET = [];
check('Σελίδα κλεισίματος: κλειστή ημέρα με σύνοψη, τερματικά και κινήσεις· επόμενη ανοιχτή με φόρμα και αρχή ό,τι έμεινε (149)', str_contains($hc, 'Κλειστή') && str_contains($hc, 'Ταμείο 1') && str_contains($hc, 'VISA 1234')
    && str_contains($hc, 'Άνοιγμα ξανά') && str_contains($hc2, 'data-rt-close') && str_contains($hc2, 'name="opening" value="149,00"'));
$rd->run("DELETE FROM rt_refunds WHERE tenant_id = {T} AND return_id = ?", [$clRet]);
$rd->run("DELETE FROM rt_returns WHERE tenant_id = {T} AND id = ?", [$clRet]);
$rd->run("DELETE FROM rt_closes WHERE tenant_id = {T}");
Providers::$fake = null;
$rd->run('DELETE FROM rt_payments WHERE tenant_id = {T}');
// ---------- Μεγάλη θέση από τη γραμμή παραγγελίας (πολλές θέσεις, έως 160)
$longBin = rtrim(str_repeat('D3A / D3B / D2AK1 / ', 8), ' /');
$rd->run('UPDATE order_lines SET bin = ? WHERE tenant_id = {T} AND findoc = ?', [$longBin, $ro2]);
try {
    $lbId = Returns::create(['findoc' => $ro2, 'received' => true]);
    $lbLines = Returns::lines($lbId);
    $lbOk = $lbLines && $lbLines[0]['bin'] === $longBin;
    $lbErr = Returns::saveLines($lbId, ['l' => [(int) $lbLines[0]['id'] => ['bin' => str_repeat('Χ', 200)]]]);
    $lbOk = $lbOk && !$lbErr && mb_strlen((string) Returns::lines($lbId)[0]['bin']) === 160;
} catch (\Throwable $e) {
    $lbOk = false;
    $lbErrMsg = $e->getMessage();
}
check('Θέση: η μεγάλη θέση της παραγγελίας (' . mb_strlen($longBin) . ' χαρ.) περνά στην επιστροφή, η χειροκίνητη κόβεται στους 160', $lbOk, $lbErrMsg ?? '');
// ---------- Καθαρισμός
$rd->run('DELETE FROM rt_gc_moves WHERE tenant_id = {T}');
$rd->run('DELETE FROM rt_giftcards WHERE tenant_id = {T}');
$rd->run('DELETE FROM rt_refunds WHERE tenant_id = {T}');
$rd->run('DELETE FROM rt_log WHERE tenant_id = {T}');
$rd->run('DELETE FROM rt_lines WHERE tenant_id = {T}');
$rd->run('DELETE FROM rt_returns WHERE tenant_id = {T}');
$rd->run("DELETE FROM outbox WHERE tenant_id = {T} AND kind = 'returns'");
$rd->run('DELETE FROM order_lines WHERE tenant_id = {T} AND findoc IN (?, ?)', [$ro1, $ro2]);
$rd->run('DELETE FROM orders WHERE tenant_id = {T} AND findoc IN (?, ?)', [$ro1, $ro2]);
$rd->run('DELETE FROM stock WHERE tenant_id = {T} AND mtrl = 880012');
$rd->run("UPDATE roles SET perms = ? WHERE tenant_id = {T} AND code = 'packer'", [$packRole['perms']]);
Auth::resetRoles();
Settings::set('returns', null);
Returns::reset();
Settings::set('modules', $rtModsBefore);
Modules::flush();
App::resetSoft1();

function Menu_allowed_rt(string $key): bool
{
    \App\Core\Menu::reset();
    return \App\Core\Menu::allowed($key);
}
