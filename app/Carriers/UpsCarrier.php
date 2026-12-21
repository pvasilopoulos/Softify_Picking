<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;
use App\Core\Settings;

/**
 * UPS — REST API με OAuth2 client credentials.
 * token: POST /security/v1/oauth/token · αποστολή: POST /api/shipments/v2409/ship ·
 * ετικέτα PDF: POST /api/labels/v2409/recovery · ακύρωση: DELETE /api/shipments/v2409/void/cancel/{id}
 */
final class UpsCarrier implements Carrier, Tracks
{
    private string $host;

    public function __construct(private readonly array $c)
    {
        foreach (['client_id' => 'Client ID', 'client_secret' => 'Client secret', 'account' => 'Αριθμός λογαριασμού (Shipper number)', 'sender_zip' => 'Τ.Κ. αποστολέα', 'sender_city' => 'Πόλη αποστολέα'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("UPS: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->host = ($c['env'] ?? '') === 'test' ? 'https://wwwcie.ups.com' : 'https://onlinetools.ups.com';
    }

    private function token(bool $fresh = false): string
    {
        $key = sha1($this->host . '|' . $this->c['client_id']);
        $t = json_decode((string) Settings::meta('ups_token'), true);
        if (!$fresh && is_array($t) && ($t['k'] ?? '') === $key && ($t['exp'] ?? 0) > time() + 60) {
            return $t['t'];
        }
        $r = Http::send('POST', $this->host . '/security/v1/oauth/token', [
            'Authorization: Basic ' . base64_encode($this->c['client_id'] . ':' . $this->c['client_secret']),
            'Content-Type: application/x-www-form-urlencoded', 'Accept: application/json', 'x-merchant-id: ' . trim((string) $this->c['account']),
        ], 'grant_type=client_credentials');
        $d = json_decode($r['body'], true);
        if ($r['status'] !== 200 || empty($d['access_token'])) {
            throw new CarrierException('UPS: η σύνδεση απέτυχε — ελέγξτε Client ID / secret' . self::err(['status' => $r['status'], 'data' => $d]));
        }
        Settings::setMeta('ups_token', json_encode(['t' => $d['access_token'], 'exp' => time() + (int) ($d['expires_in'] ?? 3600), 'k' => $key]));
        return (string) $d['access_token'];
    }

    private function req(string $method, string $path, ?array $payload = null, int $timeout = 60): array
    {
        for ($try = 0; $try < 2; $try++) {
            $r = Http::json($method, $this->host . $path, ['Authorization: Bearer ' . $this->token($try > 0), 'transId: ' . substr(bin2hex(random_bytes(8)), 0, 16), 'transactionSrc: MYSPicking'], $payload, $timeout);
            if ($r['status'] !== 401) {
                return $r;
            }
        }
        throw new CarrierException('UPS: δεν επιτρέπεται η πρόσβαση (401).');
    }

    private function party(string $name, string $phone, string $addr, string $city, string $zip, string $country): array
    {
        return ['Name' => mb_substr($name, 0, 35), 'AttentionName' => mb_substr($name, 0, 35), 'Phone' => ['Number' => preg_replace('/\D/', '', $phone) ?: '0000000000'],
            'Address' => ['AddressLine' => [mb_substr($addr, 0, 35)], 'City' => mb_substr($city, 0, 30), 'PostalCode' => preg_replace('/\s/', '', $zip), 'CountryCode' => $country]];
    }

    public function create(array $s): array
    {
        $company = (string) App::config('app.company_name', 'ESHOP');
        $shipper = $this->party($company, (string) App::config('app.company_phone', ''), (string) App::config('app.company_address', '') ?: $company, (string) $this->c['sender_city'], (string) $this->c['sender_zip'], 'GR');
        $shipper['ShipperNumber'] = trim((string) $this->c['account']);
        $to = $this->party((string) $s['name'], (string) $s['phone'], (string) $s['address'], (string) $s['city'], (string) $s['zip'], strtoupper((string) ($s['country'] ?: 'GR')));
        $to['Residential'] = '';
        $n = max(1, (int) $s['parcels']);
        $w = max(0.5, round((float) ($s['weight'] ?: 0.5) / $n, 1));
        $pkgs = [];
        for ($i = 1; $i <= $n; $i++) {
            $pkgs[] = ['Description' => 'Order ' . $s['ref'], 'Packaging' => ['Code' => '02'], 'PackageWeight' => ['UnitOfMeasurement' => ['Code' => 'KGS'], 'Weight' => (string) $w],
                'ReferenceNumber' => [['Value' => mb_substr((string) $s['ref'], 0, 35)]]];
        }
        $payload = ['ShipmentRequest' => [
            'Request' => ['RequestOption' => 'nonvalidate', 'TransactionReference' => ['CustomerContext' => (string) $s['ref']]],
            'Shipment' => [
                'Description' => mb_substr('Order ' . $s['ref'], 0, 50), 'Shipper' => $shipper, 'ShipFrom' => $shipper, 'ShipTo' => $to,
                'PaymentInformation' => ['ShipmentCharge' => ['Type' => '01', 'BillShipper' => ['AccountNumber' => trim((string) $this->c['account'])]]],
                'Service' => ['Code' => trim((string) ($this->c['service'] ?? '')) ?: '11'],
                'Package' => $n === 1 ? $pkgs[0] : $pkgs,
            ],
            'LabelSpecification' => ['LabelImageFormat' => ['Code' => 'GIF'], 'HTTPUserAgent' => 'Mozilla/4.5'],
        ]];
        if ((float) $s['cod'] > 0) {
            throw new CarrierException('UPS: η αντικαταβολή δεν υποστηρίζεται από αυτή τη σύνδεση· επιλέξτε άλλο μεταφορέα.');
        }
        $r = $this->req('POST', '/api/shipments/v2409/ship', $payload, 90);
        $res = $r['data']['ShipmentResponse']['ShipmentResults'] ?? null;
        $no = trim((string) ($res['ShipmentIdentificationNumber'] ?? ''));
        if ($r['status'] !== 200 || $no === '') {
            throw new CarrierException('UPS: η αποστολή δεν δημιουργήθηκε' . self::err($r));
        }
        $pr = $res['PackageResults'] ?? [];
        $pr = isset($pr['TrackingNumber']) ? [$pr] : (array) $pr;
        $tracks = array_values(array_filter(array_map(static fn($p) => (string) ($p['TrackingNumber'] ?? ''), $pr)));
        return ['number' => $no, 'parcels' => $tracks ?: [$no], 'test' => false];
    }

    public function cancel(array $voucher): void
    {
        $r = $this->req('DELETE', '/api/shipments/v2409/void/cancel/' . rawurlencode((string) $voucher['number']));
        if ($r['status'] !== 200) {
            throw new CarrierException('UPS: η αποστολή δεν ακυρώθηκε' . self::err($r));
        }
    }

    public function labels(array $vouchers): array
    {
        $pdfs = [];
        foreach ($vouchers as $v) {
            foreach ($v['parcel_list'] ?? [$v['number']] as $t) {
                $r = $this->req('POST', '/api/labels/v2409/recovery', ['LabelRecoveryRequest' => [
                    'LabelSpecification' => ['LabelImageFormat' => ['Code' => 'PDF'], 'HTTPUserAgent' => 'Mozilla/4.5'], 'TrackingNumber' => (string) $t,
                ]]);
                $found = AcsCarrier::findPdfs($r['data'] ?? null);
                if ($r['status'] !== 200 || !$found) {
                    throw new CarrierException("UPS: δεν επιστράφηκε PDF για το {$t}" . self::err($r));
                }
                array_push($pdfs, ...$found);
            }
        }
        return $pdfs;
    }

    /** Τύπος κίνησης UPS (activity[].status.type) → κατάσταση. I (σε μεταφορά) / X (εξαίρεση) εξειδικεύονται από την περιγραφή. */
    private const TYPES = ['D' => 'delivered', 'DO' => 'delivered', 'DD' => 'delivered', 'M' => 'created', 'MV' => 'created', 'P' => 'transit', 'I' => 'transit', 'X' => 'failed', 'RS' => 'returned', 'O' => 'out'];

    /** Παρακολούθηση: Track API GET /api/track/v1/details/{inquiryNumber} → trackResponse.shipment[0].package[0] (currentStatus, activity[]). */
    public function track(array $voucher): array
    {
        $no = (string) ($voucher['parcel_list'][0] ?? $voucher['number']);
        $r = $this->req('GET', '/api/track/v1/details/' . rawurlencode($no) . '?locale=en_US&returnSignature=false&returnMilestones=false&returnPOD=false');
        $sh = $r['data']['trackResponse']['shipment'][0] ?? null;
        $pkg = $sh['package'][0] ?? null;
        if ($r['status'] !== 200 || !is_array($pkg)) {
            $w = $sh['warnings'][0] ?? null;
            $m = is_array($w) ? ': ' . trim(($w['code'] ?? '') . ' ' . ($w['message'] ?? '')) . '.' : self::err($r);
            throw new CarrierException("UPS: η παρακολούθηση του {$no} απέτυχε" . ($r['status'] === 200 ? $m : self::err($r)));
        }
        $events = [];
        foreach (TrackUtil::list($pkg['activity'] ?? []) as $a) {
            if (!is_array($a)) {
                continue;
            }
            // Προτιμάται η ώρα GMT (μετατρέπεται σε ώρα Ελλάδας)· αλλιώς η τοπική ώρα του σημείου σάρωσης
            $gd = preg_replace('/\D/', '', (string) ($a['gmtDate'] ?? ''));
            $gt = preg_replace('/\D/', '', (string) ($a['gmtTime'] ?? ''));
            $at = strlen($gd) === 8 && $gt !== '' ? TrackUtil::time($gd . ' ' . $gt, 'UTC') : TrackUtil::time(($a['date'] ?? '') . ' ' . ($a['time'] ?? ''));
            $addr = $a['location']['address'] ?? [];
            $place = implode(', ', array_filter([trim((string) ($addr['city'] ?? '')), trim((string) ($addr['countryCode'] ?? $addr['country'] ?? ''))]));
            $events[] = ['at' => $at, 'text' => trim((string) ($a['status']['description'] ?? '')), 'place' => $place, 'type' => strtoupper(trim((string) ($a['status']['type'] ?? '')))];
        }
        $res = TrackUtil::result('unknown', '', null, $events);
        $last = $res['events'][0] ?? null;
        $cur = trim((string) ($pkg['currentStatus']['description'] ?? ''));
        $text = $cur ?: ($last['text'] ?? '');
        $type = $last['type'] ?? '';
        $g = TrackUtil::guess($text);
        $status = match (true) {
            $last === null => $g ?? 'created',
            in_array($type, ['I', 'X', 'P'], true) && $g !== null && $g !== 'created' => $g,
            default => self::TYPES[$type] ?? $g ?? 'unknown',
        };
        $out = TrackUtil::result($status, $text, $res['at'] ?? null, $res['events'] ?? []);
        foreach ($out['events'] ?? [] as $i => $e) {
            unset($out['events'][$i]['type']);
        }
        return $out;
    }

    public function test(): string
    {
        $this->token(true);
        return 'Η σύνδεση με τη UPS λειτουργεί' . (($this->c['env'] ?? '') === 'test' ? ' (περιβάλλον test)' : '') . '.';
    }

    private static function err(array $r): string
    {
        $e = $r['data']['response']['errors'][0] ?? null;
        $m = is_array($e) ? trim(($e['code'] ?? '') . ' ' . ($e['message'] ?? '')) : '';
        return ' (HTTP ' . $r['status'] . ($m !== '' ? ': ' . $m : '') . ').';
    }
}
