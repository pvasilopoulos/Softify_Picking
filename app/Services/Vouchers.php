<?php
declare(strict_types=1);

namespace App\Services;

use App\Carriers\Carriers;
use App\Core\App;
use App\Core\Auth;

/** Voucher μεταφορέα ανά παραγγελία (ένα ενεργό ανά παραγγελία· ξαναχρησιμοποιείται αν υπάρχει). */
final class Vouchers
{
    public function active(int $findoc): ?array
    {
        // Μετά από μερική αποστολή η παραγγελία ξαναγίνεται εκκρεμής: το voucher της πρώτης αποστολής δεν ξαναχρησιμοποιείται
        $v = App::db()->one("SELECT * FROM vouchers WHERE tenant_id = {T} AND findoc = ? AND status = 'active'
            AND created_at >= COALESCE((SELECT reopened_at FROM orders WHERE tenant_id = {T} AND findoc = ?), '1900-01-01') ORDER BY id DESC LIMIT 1", [$findoc, $findoc]);
        if ($v) {
            $v['parcel_list'] = json_decode((string) $v['parcel_numbers'], true) ?: [$v['number']];
        }
        return $v;
    }

    /**
     * Έκδοση voucher (ή επιστροφή του υπάρχοντος).
     * @param string|null $manual αριθμός voucher που γράφει ο χρήστης (χειροκίνητοι μεταφορείς)
     */
    public function issue(int $findoc, int $parcels = 1, ?float $weight = null, ?string $manual = null): ?array
    {
        if ($v = $this->active($findoc)) {
            return $v;
        }
        $db = App::db();
        $o = $db->one('SELECT * FROM orders WHERE tenant_id = {T} AND findoc = ?', [$findoc]) ?? throw new \RuntimeException('Η παραγγελία δεν βρέθηκε.');
        $carrier = Carriers::forOrder($o);
        if (!Carriers::issuesVoucher($carrier)) {
            return null;   // χωρίς μεταφορέα / παραλαβή από κατάστημα / απλός μεταφορέας: δεν χρειάζεται voucher
        }
        $mode = Carriers::config()[$carrier]['mode'];
        $parcels = max(1, min(20, $parcels));
        if ($mode === 'manual') {
            $manual = trim((string) $manual);
            if ($manual === '') {
                throw new \RuntimeException(Carriers::name($carrier) . ': γράψτε τον αριθμό voucher.');
            }
            $res = ['number' => $manual, 'parcels' => [$manual], 'test' => false];
        } else {
            // Μοναδικός αριθμός αναφοράς: μετά από ακύρωση ο μεταφορέας μπορεί να μη δέχεται ξανά τον ίδιο
            $prev = (int) $db->value('SELECT COUNT(*) FROM vouchers WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
            $value = (float) $db->value('SELECT COALESCE(SUM(lineval), 0) FROM order_lines WHERE tenant_id = {T} AND findoc = ?', [$findoc]);
            $tc = microtime(true);
            try {
                $res = Carriers::make($carrier)->create([
                    'findoc' => $findoc, 'ref' => $o['fincode'] . ($prev ? '-' . ($prev + 1) : ''), 'name' => $o['customer_name'], 'phone' => $o['phone'],
                    'email' => $o['email'] ?? null, 'address' => $o['ship_address'], 'city' => $o['ship_city'], 'zip' => $o['ship_zip'], 'country' => 'GR',
                    'cod' => (float) $o['cod_amount'], 'value' => $value, 'parcels' => $parcels, 'weight' => $weight, 'locker' => $o['locker_id'], 'comments' => $o['comments'],
                    'opts' => (array) (json_decode((string) ($o['carrier_opts'] ?? ''), true) ?: []),
                ]);
            } catch (\App\Carriers\CarrierException $e) {
                event('voucher_error', (string) $findoc, ['carrier' => $carrier, 'error' => $e->getMessage(), 'uncertain' => $e->uncertain]);
                throw new \RuntimeException($e->getMessage() . ($e->uncertain ? ' Ελέγξτε στο portal του μεταφορέα αν δημιουργήθηκε η αποστολή πριν ξαναδοκιμάσετε.' : ''));
            }
        }
        $msCreate = isset($tc) ? (int) round((microtime(true) - $tc) * 1000) : null;
        $source = $mode === 'manual' ? 'manual' : ($res['test'] ? 'test' : 'live');
        $db->insert('vouchers', ['findoc' => $findoc, 'carrier' => $carrier, 'number' => $res['number'], 'parcels' => count($res['parcels']),
            'parcel_numbers' => json_encode($res['parcels']), 'weight' => $weight, 'cod' => (float) $o['cod_amount'], 'status' => 'active',
            'test' => $res['test'] ? 1 : 0, 'source' => $source, 'ext_id' => $res['ext_id'] ?? null, 'created_by' => Auth::id(), 'created_at' => now()]);
        $db->update('orders', ['voucher' => $res['number'], 'carrier' => $carrier], 'findoc = ?', [$findoc]);
        $v = $this->active($findoc);
        $msLabel = null;
        if ($source === 'live') {
            // Η ετικέτα κατεβαίνει αμέσως (στην ίδια σύνδεση): τυπώνεται χωρίς αναμονή και η ACS τη θεωρεί «τυπωμένη» για τη λίστα παραλαβής
            $tl = microtime(true);
            try {
                Carriers::labelPdfs($v);
            } catch (\Throwable $e) {
                event('label_error', (string) $findoc, ['carrier' => $carrier, 'error' => $e->getMessage()]);
            }
            $msLabel = (int) round((microtime(true) - $tl) * 1000);
        }
        // Χρόνοι μεταφορέα (ms) στο log για διάγνωση ταχύτητας
        event('voucher', (string) $findoc, ['carrier' => $carrier, 'number' => $res['number'], 'parcels' => count($res['parcels']), 'source' => $source, 'ms_create' => $msCreate, 'ms_label' => $msLabel]);
        return $v;
    }

    /** Ακύρωση· επιστρέφει σημείωση όταν ο μεταφορέας δεν ακυρώνει μέσω API (π.χ. ΕΛΤΑ, DHL). */
    public function cancel(int $findoc): ?string
    {
        $v = $this->active($findoc) ?? throw new \RuntimeException('Δεν υπάρχει ενεργό voucher.');
        if (($v['source'] ?? '') === 'live') {
            Carriers::live($v['carrier'])->cancel($v);
            foreach (glob(\App\Core\Tenant::dir() . '/labels/' . preg_replace('/[^\w\-]/', '_', $v['carrier'] . '_' . $v['number']) . '_*.pdf') ?: [] as $file) {
                @unlink($file);
            }
        }
        App::db()->update('vouchers', ['status' => 'cancelled', 'cancelled_at' => now()], 'id = ?', [$v['id']]);
        App::db()->update('orders', ['voucher' => null], 'findoc = ?', [$findoc]);
        event('voucher_cancel', (string) $findoc, ['number' => $v['number']]);
        return (($v['source'] ?? '') === 'live') ? (\App\Carriers\Carriers::CANCEL_NOTES[$v['carrier']] ?? null) : null;
    }
}
