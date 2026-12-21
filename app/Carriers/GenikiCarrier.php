<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;
use App\Core\Settings;

/**
 * Γενική Ταχυδρομική — JobServicesV2.asmx (SOAP 1.1). Κλειδί από Authenticate, επαναχρησιμοποιείται μέχρι τον κωδικό 11.
 * CreateJob → JobId + Voucher · GetVouchersPdf (HTTP GET, σκέτο PDF) · CancelJob · ClosePendingJobs στο τέλος της ημέρας.
 * Αντικαταβολή: υπηρεσία «ΑΜ» (ελληνικά γράμματα).
 */
final class GenikiCarrier implements Carrier, Tracks
{
    public const NS = 'http://voucher.taxydromiki.gr/JobServicesV2.asmx';
    public const PROD = 'https://voucher.taxydromiki.gr/JobServicesV2.asmx';
    public const TEST = 'https://testvoucher.taxydromiki.gr/JobServicesV2.asmx';

    private const CODES = [1 => 'αποτυχία πιστοποίησης (username / password / app key)', 2 => 'δεν υποστηρίζεται', 3 => 'κενά στοιχεία', 4 => 'μη επιτρεπτή ενέργεια (η αποστολή έχει κλείσει;)',
        5 => 'εξαντλήθηκαν οι αριθμοί voucher', 6 => 'εξαντλήθηκαν οι αριθμοί δεμάτων', 700 => 'λείπει όνομα, διεύθυνση ή πόλη', 701 => 'αντικαταβολή χωρίς ποσό', 702 => 'ποσό αντικαταβολής χωρίς υπηρεσία',
        703 => 'υπέρβαση ορίου αντικαταβολής', 706 => 'η ημερομηνία παραλαβής είναι παλαιότερη από σήμερα', 8 => 'σφάλμα βάσης του μεταφορέα', 9 => 'δεν υπάρχει', 10 => 'δεν επιτρέπεται',
        11 => 'το κλειδί έληξε', 12 => 'σφάλμα εκτέλεσης', 13 => 'η αποστολή είναι ακυρωμένη', 14 => 'ο server είναι απασχολημένος', 15 => 'όριο αιτημάτων'];

    private string $url;

    public function __construct(private readonly array $c)
    {
        foreach (['username' => 'Username', 'password' => 'Password', 'app_key' => 'Application key'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("Γενική Ταχυδρομική: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->url = ($c['env'] ?? '') === 'test' ? self::TEST : self::PROD;
    }

    private static function codeMsg(int $code): string
    {
        return "κωδικός {$code}" . (isset(self::CODES[$code]) ? ' — ' . self::CODES[$code] : '');
    }

    private function key(bool $fresh = false): string
    {
        $id = sha1($this->url . '|' . $this->c['username']);
        $t = json_decode((string) Settings::meta('geniki_key'), true);
        if (!$fresh && is_array($t) && ($t['k'] ?? '') === $id && ($t['at'] ?? 0) > time() - 6 * 3600) {
            return $t['t'];
        }
        $r = Http::soap($this->url, self::NS . '/Authenticate', 'Authenticate', self::NS, ['sUsrName' => $this->c['username'], 'sUsrPwd' => $this->c['password'], 'applicationKey' => $this->c['app_key']]);
        $res = $r['xml']?->AuthenticateResult;
        if (!$res || (int) $res->Result !== 0 || trim((string) $res->Key) === '') {
            throw new CarrierException('Γενική Ταχυδρομική: η σύνδεση απέτυχε (' . ($res ? self::codeMsg((int) $res->Result) : 'HTTP ' . $r['status']) . ').');
        }
        Settings::setMeta('geniki_key', json_encode(['t' => (string) $res->Key, 'at' => time(), 'k' => $id]));
        return (string) $res->Key;
    }

    /** Κλήση με κλειδί· σε κωδικό 11 ξαναπαίρνει κλειδί μία φορά. $keyField: όνομα του πεδίου κλειδιού στη μέθοδο. */
    private function call(string $method, array $fields, string $keyField = 'sAuthKey', int $timeout = 45): \SimpleXMLElement
    {
        for ($try = 0; $try < 2; $try++) {
            $r = Http::soap($this->url, self::NS . '/' . $method, $method, self::NS, [$keyField => $this->key($try > 0)] + $fields, $timeout);
            $res = $r['xml']?->{$method . 'Result'};
            if (!$res) {
                throw new CarrierException("Γενική Ταχυδρομική: μη αναμενόμενη απάντηση στο {$method} (HTTP {$r['status']}).");
            }
            $code = $res->count() ? (int) $res->Result : (int) (string) $res;
            if ($code !== 11) {
                return $res;
            }
        }
        throw new CarrierException('Γενική Ταχυδρομική: ' . self::codeMsg(11) . '.');
    }

    public function create(array $s): array
    {
        $cod = round((float) $s['cod'], 2);
        $phone = BoxNowCarrier::phone((string) $s['phone']) ?? '';
        $record = [
            'OrderId' => mb_substr((string) $s['ref'], 0, 50), 'Name' => mb_substr((string) $s['name'], 0, 60), 'Address' => mb_substr((string) $s['address'], 0, 60),
            'Email' => (string) ($s['email'] ?? ''), 'Country' => 'Ελλάδα', 'CountryIso' => $s['country'] ?: 'GR', 'City' => mb_substr((string) $s['city'], 0, 40),
            'Telephone' => $phone, 'Zip' => preg_replace('/\s/', '', (string) $s['zip']), 'Destination' => '', 'Courier' => '',
            'Pieces' => max(1, (int) $s['parcels']), 'Weight' => number_format(max(0.5, (float) ($s['weight'] ?: 0.5)), 2, '.', ''),
            'Comments' => mb_substr((string) ($s['comments'] ?? ''), 0, 40), 'Services' => $cod > 0 ? 'ΑΜ' : '',
            'CodAmount' => number_format(max(0, $cod), 2, '.', ''), 'InsAmount' => '0', 'VoucherNo' => '', 'SubCode' => trim((string) ($this->c['sub_code'] ?? '')),
            'BelongsTo' => '', 'DeliverTo' => '', 'ReceivedDate' => date('Y-m-d\TH:i:s'), 'ContentsDescription' => '', 'SendAndReturnRecipient' => '', 'ExtraInfo' => '',
        ];
        $res = $this->call('CreateJob', ['oVoucher' => $record, 'eType' => 'Voucher'], 'sAuthKey', 60);
        $code = (int) $res->Result;
        $main = trim((string) $res->Voucher);
        if ($code !== 0 || $main === '') {
            throw new CarrierException('Γενική Ταχυδρομική: η αποστολή δεν δημιουργήθηκε (' . self::codeMsg($code) . ').');
        }
        $all = [$main];
        foreach ($res->SubVouchers->Record ?? [] as $sub) {
            if (($n = trim((string) ($sub->VoucherNo ?? ''))) !== '') {
                $all[] = $n;
            }
        }
        return ['number' => $main, 'parcels' => array_values(array_unique($all)), 'test' => false, 'ext_id' => (string) $res->JobId];
    }

    public function cancel(array $voucher): void
    {
        $job = trim((string) ($voucher['ext_id'] ?? ''));
        if ($job === '') {
            throw new CarrierException('Γενική Ταχυδρομική: λείπει ο αριθμός εργασίας (JobId)· ακυρώστε την αποστολή από το portal.');
        }
        $code = (int) (string) $this->call('CancelJob', ['nJobId' => $job, 'bCancel' => true]);
        if ($code !== 0 && $code !== 13) {
            throw new CarrierException('Γενική Ταχυδρομική: η αποστολή δεν ακυρώθηκε (' . self::codeMsg($code) . ').');
        }
    }

    public function labels(array $vouchers): array
    {
        $format = in_array($this->c['format'] ?? '', ['Sticker', 'Flyer', 'StickerF6'], true) ? $this->c['format'] : 'Sticker';
        $pdfs = [];
        foreach (array_chunk(array_column($vouchers, 'number'), 30) as $chunk) {
            for ($try = 0; $try < 2; $try++) {
                $q = 'authKey=' . rawurlencode($this->key($try > 0));
                foreach ($chunk as $v) {
                    $q .= '&voucherNumbers=' . rawurlencode((string) $v);
                }
                $r = Http::send('GET', $this->url . '/GetVouchersPdf?' . $q . '&format=' . $format . '&extraInfoFormat=None', [], null, 60);
                if (str_starts_with($r['body'], '%PDF')) {
                    $pdfs[] = $r['body'];
                    continue 2;
                }
                if ((int) trim(strip_tags($r['body'])) !== 11) {
                    break;
                }
            }
            throw new CarrierException('Γενική Ταχυδρομική: δεν επιστράφηκε PDF ετικέτας (' . self::codeMsg((int) trim(strip_tags($r['body']))) . ').');
        }
        return $pdfs;
    }

    /** Κλείσιμο των αποστολών της ημέρας (υποχρεωτικό για παραλαβή από τη Γενική). */
    public function closeDay(): string
    {
        $code = (int) (string) $this->call('ClosePendingJobs', []);
        if ($code !== 0) {
            throw new CarrierException('Γενική Ταχυδρομική: το κλείσιμο ημέρας απέτυχε (' . self::codeMsg($code) . ').');
        }
        return 'Οι αποστολές της ημέρας στη Γενική Ταχυδρομική έκλεισαν.';
    }

    /** Κωδικοί σημείων ελέγχου (Checkpoint/StatusCode) που αναγνωρίζονται με βεβαιότητα. C_EA_*: πρόβλημα παράδοσης. */
    private const CHECKPOINTS = ['C_W2' => 'delivered', 'C_P1' => 'delivered', 'C_S2' => 'delivered', 'C_NW' => 'created', 'C_SC' => 'created', 'C_KK' => 'created',
        'C_W3' => 'transit', 'C_A1' => 'transit', 'C_K8' => 'transit'];

    /** Παρακολούθηση: TrackAndTrace (authKey, voucherNo, language) → Checkpoints, Status, DeliveryDate, Consignee. */
    public function track(array $voucher): array
    {
        $no = (string) $voucher['number'];
        $res = $this->call('TrackAndTrace', ['voucherNo' => $no, 'language' => 'el'], 'authKey');
        $code = (int) $res->Result;
        if ($code !== 0) {
            throw new CarrierException("Γενική Ταχυδρομική: η παρακολούθηση του {$no} απέτυχε (" . self::codeMsg($code) . ').');
        }
        $events = [];
        foreach ($res->Checkpoints->Checkpoint ?? [] as $cp) {
            $events[] = ['at' => TrackUtil::time((string) $cp->StatusDate), 'text' => trim((string) $cp->Status), 'place' => trim((string) $cp->Shop), 'code' => strtoupper(trim((string) $cp->StatusCode))];
        }
        $r = TrackUtil::result('unknown', '', null, $events);
        $last = $r['events'][0] ?? ['text' => '', 'code' => ''];
        $top = trim((string) $res->Status);
        $delivered = TrackUtil::time((string) $res->DeliveryDate);
        $status = match (true) {
            in_array(TrackUtil::guess($top), ['returned', 'cancelled'], true) => TrackUtil::guess($top),
            $delivered !== null || str_contains(TrackUtil::norm($top), 'ΠΑΡΑΔΟΜΕΝ') => 'delivered',
            str_starts_with((string) $last['code'], 'C_EA_') => 'failed',
            default => TrackUtil::guess($last['text']) ?? self::CHECKPOINTS[$last['code']] ?? TrackUtil::guess($top) ?? ($events ? 'transit' : 'created'),
        };
        $text = $top !== '' ? $top . ($last['text'] !== '' && $last['text'] !== $top ? ' — ' . $last['text'] : '') : $last['text'];
        if ($status === 'delivered' && ($who = trim((string) $res->Consignee)) !== '' && !str_contains($text, $who)) {
            $text .= " ({$who})";
        }
        $out = TrackUtil::result($status, $text, $r['at'] ?? $delivered, $r['events'] ?? []);
        foreach ($out['events'] ?? [] as $i => $e) {
            unset($out['events'][$i]['code']);
        }
        return $out;
    }

    public function test(): string
    {
        $this->key(true);
        return 'Η σύνδεση με τη Γενική Ταχυδρομική λειτουργεί' . (($this->c['env'] ?? '') === 'test' ? ' (περιβάλλον test)' : '') . '.';
    }
}
