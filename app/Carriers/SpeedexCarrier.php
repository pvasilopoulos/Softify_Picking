<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\Settings;

/**
 * Speedex — accesspoint.asmx (SOAP 1.1, namespace https://spdxws.gr/).
 * CreateSession → sessionId (σε 1401 νέα συνεδρία) · CreateBOL → voucher_code · GetBOLPdf → PDF base64 · CancelBOL.
 * returnCode 1 = OK, 100 = λάθος στοιχεία, 1401 = η συνεδρία έληξε.
 */
final class SpeedexCarrier implements Carrier, Tracks
{
    public const NS = 'https://spdxws.gr/';
    public const PROD = 'https://spdxws.gr/accesspoint.asmx';
    public const TEST = 'https://devspdxws.gr/accesspoint.asmx';

    private string $url;

    public function __construct(private readonly array $c)
    {
        foreach (['username' => 'Username', 'password' => 'Password', 'customer_id' => 'Κωδικός πελάτη (Customer ID)', 'agreement_id' => 'Κωδικός σύμβασης (Agreement ID)'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("Speedex: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->url = ($c['env'] ?? '') === 'test' ? self::TEST : self::PROD;
    }

    private function session(bool $fresh = false): string
    {
        $id = sha1($this->url . '|' . $this->c['username']);
        $t = json_decode((string) Settings::meta('speedex_session'), true);
        if (!$fresh && is_array($t) && ($t['k'] ?? '') === $id && ($t['at'] ?? 0) > time() - 3 * 3600) {
            return $t['t'];
        }
        $r = Http::soap($this->url, self::NS . 'CreateSession', 'CreateSession', self::NS, ['username' => $this->c['username'], 'password' => $this->c['password']]);
        $x = $r['xml'];
        if (!$x || (int) $x->returnCode !== 1 || trim((string) $x->sessionId) === '') {
            throw new CarrierException('Speedex: η σύνδεση απέτυχε (' . ($x ? (int) $x->returnCode . ' ' . trim((string) $x->returnMessage) : 'HTTP ' . $r['status']) . ').');
        }
        Settings::setMeta('speedex_session', json_encode(['t' => (string) $x->sessionId, 'at' => time(), 'k' => $id]));
        return (string) $x->sessionId;
    }

    private function call(string $method, array $fields, int $timeout = 45): \SimpleXMLElement
    {
        for ($try = 0; $try < 2; $try++) {
            $r = Http::soap($this->url, self::NS . $method, $method, self::NS, ['sessionID' => $this->session($try > 0)] + $fields, $timeout);
            $x = $r['xml'];
            if (!$x) {
                throw new CarrierException("Speedex: μη αναμενόμενη απάντηση στο {$method} (HTTP {$r['status']}).");
            }
            if ((int) $x->returnCode !== 1401) {
                return $x;
            }
        }
        throw new CarrierException('Speedex: η συνεδρία έληξε και δεν ανανεώθηκε (1401).');
    }

    private static function fail(string $what, \SimpleXMLElement $x): CarrierException
    {
        $st = [];
        foreach ($x->statusList->string ?? [] as $s) {
            if (trim((string) $s) !== '') {
                $st[] = trim((string) $s);
            }
        }
        return new CarrierException("Speedex: {$what} (" . (int) $x->returnCode . ' ' . trim((string) $x->returnMessage . ($st ? ' — ' . implode('; ', $st) : '')) . ').');
    }

    public function create(array $s): array
    {
        $cod = round((float) $s['cod'], 2);
        $n = max(1, (int) $s['parcels']);
        $addr = trim((string) $s['address']) . (trim((string) $s['city']) !== '' ? ', ' . trim((string) $s['city']) : '');
        $bol = [
            '_cust_Flag' => 0, 'BranchBankCode' => '', 'Comments_2853_1' => mb_substr((string) ($s['comments'] ?? ''), 0, 40),
            'Items' => $n, 'Paratiriseis_2853_1' => mb_substr('Παρ. ' . $s['ref'], 0, 40), 'PayCode_Flag' => 1,
            'Pod_Amount_Cash' => number_format(max(0, $cod), 2, '.', ''), 'Pod_Amount_Description' => $cod > 0 ? 'M' : '',
            'RCV_Addr1' => mb_substr($addr, 0, 50), 'RCV_Country' => $s['country'] ?: 'GR', 'RCV_Name' => mb_substr((string) $s['name'], 0, 50),
            'RCV_Tel1' => mb_substr(preg_replace('/[^\d+]/', '', (string) $s['phone']), 0, 30), 'RCV_Zip_Code' => substr(preg_replace('/\D/', '', (string) $s['zip']), 0, 5),
            'Saturday_Delivery' => 0, 'Security_Value' => 0, 'Snd_agreement_id' => trim((string) $this->c['agreement_id']),
            'SND_Customer_Id' => trim((string) $this->c['customer_id']), 'Time_Limit' => '0',
            'Voucher_Weight' => number_format(max(0.5 * $n, (float) ($s['weight'] ?: 0.5 * $n)), 2, '.', ''),
        ];
        $x = $this->call('CreateBOL', ['inListPod' => ['BOL' => $bol], 'tableFlag' => 3], 60);
        $main = trim((string) ($x->outListPod->BOL[0]->voucher_code ?? ''));
        if ((int) $x->returnCode !== 1 || $main === '') {
            throw self::fail('η αποστολή δεν δημιουργήθηκε', $x);
        }
        return ['number' => $main, 'parcels' => [$main], 'test' => false];
    }

    public function cancel(array $voucher): void
    {
        $x = $this->call('CancelBOL', ['voucherID' => (string) $voucher['number']]);
        if ((int) $x->returnCode !== 1) {
            throw self::fail('η αποστολή δεν ακυρώθηκε', $x);
        }
    }

    public function labels(array $vouchers): array
    {
        $paper = (int) ($this->c['paper'] ?? 0) ?: 4;
        $pdfs = [];
        foreach (array_chunk(array_column($vouchers, 'number'), 20) as $chunk) {
            $x = $this->call('GetBOLPdf', ['voucherIDs' => ['string' => array_map('strval', $chunk)], 'perVoucher' => false, 'paperType' => $paper], 60);
            if ((int) $x->returnCode !== 1) {
                throw self::fail('δεν επιστράφηκε PDF ετικέτας', $x);
            }
            foreach ($x->GetBOLPdfResult->Voucher ?? [] as $v) {
                $b = base64_decode((string) $v->pdf, true);
                if ($b !== false && str_starts_with($b, '%PDF')) {
                    $pdfs[] = $b;
                }
            }
        }
        if (!$pdfs) {
            throw new CarrierException('Speedex: δεν επιστράφηκε PDF ετικέτας.');
        }
        return $pdfs;
    }

    /**
     * Παρακολούθηση: GetTraceByVoucher (sessionID, VoucherID) → checkpoints/Checkpoint {Branch, CheckpointDate, StatusCode, StatusDesc, StatusDescENU}.
     * Η Speedex δεν δημοσιεύει λίστα κωδικών: η κατάσταση βγαίνει από την περιγραφή (ελληνική, αλλιώς αγγλική).
     */
    public function track(array $voucher): array
    {
        $no = (string) $voucher['number'];
        $x = $this->call('GetTraceByVoucher', ['VoucherID' => $no]);
        if ((int) $x->returnCode !== 1) {
            throw self::fail("η παρακολούθηση του {$no} απέτυχε", $x);
        }
        $events = [];
        foreach ($x->checkpoints->Checkpoint ?? [] as $cp) {
            $gr = trim((string) $cp->StatusDesc);
            $en = trim((string) $cp->StatusDescENU);
            $notes = trim((string) $cp->SpeedexComments1);
            $events[] = ['at' => TrackUtil::time((string) $cp->CheckpointDate), 'text' => ($gr ?: $en) . ($notes !== '' ? ' — ' . $notes : ''), 'place' => trim((string) $cp->Branch), 'gr' => $gr, 'en' => $en];
        }
        $r = TrackUtil::result('unknown', '', null, $events);
        $last = $r['events'][0] ?? null;
        $status = $last ? (TrackUtil::guess($last['gr']) ?? TrackUtil::guess($last['en']) ?? 'transit') : 'created';
        $out = TrackUtil::result($status, $last ? ($last['gr'] ?: $last['en']) : 'Δεν υπάρχουν κινήσεις ακόμη.', $r['at'] ?? null, $r['events'] ?? []);
        foreach ($out['events'] ?? [] as $i => $e) {
            unset($out['events'][$i]['gr'], $out['events'][$i]['en']);
        }
        return $out;
    }

    public function test(): string
    {
        $this->session(true);
        return 'Η σύνδεση με τη Speedex λειτουργεί' . (($this->c['env'] ?? '') === 'test' ? ' (περιβάλλον test)' : '') . '.';
    }
}
