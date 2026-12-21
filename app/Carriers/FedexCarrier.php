<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;
use App\Core\Settings;

/**
 * FedEx — REST API (developer.fedex.com) με OAuth2 client credentials.
 * token: POST /oauth/token · αποστολή: POST /ship/v1/shipments (η ετικέτα PDF επιστρέφεται μόνο εκεί) ·
 * ακύρωση: PUT /ship/v1/shipments/cancel. Η FedEx δέχεται μόνο λατινικούς χαρακτήρες: τα ελληνικά μεταγράφονται.
 */
final class FedexCarrier implements Carrier, Tracks
{
    public const SERVICES = [
        'FEDEX_INTERNATIONAL_PRIORITY' => 'International Priority',
        'FEDEX_REGIONAL_ECONOMY' => 'Regional Economy (ΕΕ)',
        'INTERNATIONAL_ECONOMY' => 'International Economy',
        'FEDEX_INTERNATIONAL_CONNECT_PLUS' => 'International Connect Plus',
        'FEDEX_INTERNATIONAL_PRIORITY_EXPRESS' => 'International Priority Express',
    ];

    private string $host;

    public function __construct(private readonly array $c)
    {
        foreach (['client_id' => 'API key (Client ID)', 'client_secret' => 'Secret key', 'account' => 'Αριθμός λογαριασμού', 'sender_zip' => 'Τ.Κ. αποστολέα', 'sender_city' => 'Πόλη αποστολέα'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("FedEx: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->host = ($c['env'] ?? '') === 'test' ? 'https://apis-sandbox.fedex.com' : 'https://apis.fedex.com';
    }

    private function token(bool $fresh = false): string
    {
        $key = sha1($this->host . '|' . $this->c['client_id']);
        $t = json_decode((string) Settings::meta('fedex_token'), true);
        if (!$fresh && is_array($t) && ($t['k'] ?? '') === $key && ($t['exp'] ?? 0) > time() + 60) {
            return $t['t'];
        }
        $r = Http::send('POST', $this->host . '/oauth/token', ['Content-Type: application/x-www-form-urlencoded', 'Accept: application/json'],
            http_build_query(['grant_type' => 'client_credentials', 'client_id' => trim((string) $this->c['client_id']), 'client_secret' => trim((string) $this->c['client_secret'])]));
        $d = json_decode($r['body'], true);
        if ($r['status'] !== 200 || empty($d['access_token'])) {
            throw new CarrierException('FedEx: η σύνδεση απέτυχε — ελέγξτε API key / Secret key' . self::err(['status' => $r['status'], 'data' => $d]));
        }
        Settings::setMeta('fedex_token', (string) json_encode(['t' => $d['access_token'], 'exp' => time() + (int) ($d['expires_in'] ?? 3600), 'k' => $key]));
        return (string) $d['access_token'];
    }

    private function req(string $method, string $path, ?array $payload = null, int $timeout = 60): array
    {
        for ($try = 0; $try < 2; $try++) {
            $r = Http::json($method, $this->host . $path, ['Authorization: Bearer ' . $this->token($try > 0), 'X-locale: en_US'], $payload, $timeout);
            if ($r['status'] !== 401) {
                return $r;
            }
        }
        throw new CarrierException('FedEx: δεν επιτρέπεται η πρόσβαση (401).');
    }

    /** Ελληνικά → λατινικά (ELOT 743, απλοποιημένο) και αφαίρεση ό,τι δεν είναι ASCII. */
    public static function latin(string $s, int $max = 35): string
    {
        static $map = ['ΑΥ' => 'AV', 'ΕΥ' => 'EV', 'ΟΥ' => 'OU', 'ΜΠ' => 'B', 'ΝΤ' => 'NT', 'ΓΚ' => 'GK', 'ΓΓ' => 'NG', 'Α' => 'A', 'Β' => 'V', 'Γ' => 'G', 'Δ' => 'D', 'Ε' => 'E',
            'Ζ' => 'Z', 'Η' => 'I', 'Θ' => 'TH', 'Ι' => 'I', 'Κ' => 'K', 'Λ' => 'L', 'Μ' => 'M', 'Ν' => 'N', 'Ξ' => 'X', 'Ο' => 'O', 'Π' => 'P', 'Ρ' => 'R', 'Σ' => 'S', 'Τ' => 'T',
            'Υ' => 'Y', 'Φ' => 'F', 'Χ' => 'CH', 'Ψ' => 'PS', 'Ω' => 'O'];
        $u = mb_strtoupper(strtr($s, ['ά' => 'α', 'έ' => 'ε', 'ή' => 'η', 'ί' => 'ι', 'ϊ' => 'ι', 'ΐ' => 'ι', 'ό' => 'ο', 'ύ' => 'υ', 'ϋ' => 'υ', 'ΰ' => 'υ', 'ώ' => 'ω', 'ς' => 'σ',
            'Ά' => 'Α', 'Έ' => 'Ε', 'Ή' => 'Η', 'Ί' => 'Ι', 'Ϊ' => 'Ι', 'Ό' => 'Ο', 'Ύ' => 'Υ', 'Ϋ' => 'Υ', 'Ώ' => 'Ω']));
        $out = strtr($u, $map);
        $out = trim((string) preg_replace('/\s+/', ' ', (string) preg_replace('/[^\x20-\x7E]/', '', $out)));
        return substr($out, 0, $max);
    }

    private function party(string $name, string $phone, string $addr, string $city, string $zip, string $country, ?string $email = null): array
    {
        $a = self::latin($addr, 70);
        return [
            'contact' => array_filter(['personName' => self::latin($name) ?: 'CUSTOMER', 'companyName' => self::latin($name) ?: null,
                'phoneNumber' => substr((string) preg_replace('/\D/', '', $phone), -15) ?: '0000000000', 'emailAddress' => $email ?: null]),
            'address' => ['streetLines' => array_values(array_filter([substr($a, 0, 35), substr($a, 35, 35)])), 'city' => self::latin($city) ?: 'ATHENS',
                'postalCode' => (string) preg_replace('/\s/', '', $zip), 'countryCode' => $country],
        ];
    }

    public function payload(array $s): array
    {
        $company = (string) App::config('app.company_name', 'ESHOP');
        $country = strtoupper((string) ($s['country'] ?: 'GR'));
        $n = max(1, (int) $s['parcels']);
        $w = max(0.5, round((float) ($s['weight'] ?: 0.5) / $n, 1));
        $items = [];
        for ($i = 1; $i <= $n; $i++) {
            $items[] = ['sequenceNumber' => $i, 'weight' => ['units' => 'KG', 'value' => $w],
                'customerReferences' => [['customerReferenceType' => 'CUSTOMER_REFERENCE', 'value' => substr(self::latin((string) $s['ref'], 30), 0, 30)]]];
        }
        return [
            'labelResponseOptions' => 'LABEL',
            'accountNumber' => ['value' => trim((string) $this->c['account'])],
            'requestedShipment' => [
                'shipper' => $this->party($company, (string) App::config('app.company_phone', ''), (string) App::config('app.company_address', '') ?: $company,
                    (string) $this->c['sender_city'], (string) $this->c['sender_zip'], 'GR'),
                'recipients' => [$this->party((string) $s['name'], (string) $s['phone'], (string) $s['address'], (string) $s['city'], (string) $s['zip'], $country, $s['email'] ?? null)],
                'shipDatestamp' => date('Y-m-d'),
                'serviceType' => isset(self::SERVICES[(string) ($this->c['service'] ?? '')]) ? (string) $this->c['service'] : 'FEDEX_INTERNATIONAL_PRIORITY',
                'packagingType' => 'YOUR_PACKAGING',
                'pickupType' => 'USE_SCHEDULED_PICKUP',
                'shippingChargesPayment' => ['paymentType' => 'SENDER'],
                'labelSpecification' => ['imageType' => 'PDF', 'labelStockType' => ($this->c['paper'] ?? '') === 'A4' ? 'PAPER_85X11_TOP_HALF_LABEL' : 'PAPER_4X6'],
                'totalPackageCount' => $n,
                'requestedPackageLineItems' => $items,
            ],
        ];
    }

    public function create(array $s): array
    {
        if ((float) $s['cod'] > 0) {
            throw new CarrierException('FedEx: η αντικαταβολή δεν υποστηρίζεται από αυτή τη σύνδεση· επιλέξτε άλλο μεταφορέα.');
        }
        $r = $this->req('POST', '/ship/v1/shipments', $this->payload($s), 90);
        $sh = $r['data']['output']['transactionShipments'][0] ?? null;
        $no = trim((string) ($sh['masterTrackingNumber'] ?? ''));
        if ($r['status'] !== 200 || $no === '') {
            throw new CarrierException('FedEx: η αποστολή δεν δημιουργήθηκε' . self::err($r));
        }
        $tracks = [];
        $pdfs = [];
        foreach ((array) ($sh['pieceResponses'] ?? []) as $p) {
            if (($t = trim((string) ($p['trackingNumber'] ?? ''))) !== '') {
                $tracks[] = $t;
            }
            foreach ((array) ($p['packageDocuments'] ?? []) as $doc) {
                $b = base64_decode((string) ($doc['encodedLabel'] ?? ''), true);
                if ($b !== false && str_starts_with($b, '%PDF')) {
                    $pdfs[] = $b;
                }
            }
        }
        self::cacheLabels($no, $pdfs);
        return ['number' => $no, 'parcels' => $tracks ?: [$no], 'test' => ($this->c['env'] ?? '') === 'test'];
    }

    /** Η ετικέτα δίνεται μόνο στη δημιουργία: φυλάσσεται εκεί όπου τη βρίσκει το Carriers::labelPdfs. */
    private static function cacheLabels(string $no, array $pdfs): void
    {
        $dir = \App\Core\Tenant::dir() . '/labels';
        is_dir($dir) || mkdir($dir, 0775, true);
        foreach ($pdfs as $i => $pdf) {
            file_put_contents($dir . '/' . preg_replace('/[^\w\-]/', '_', 'FEDEX_' . $no) . '_' . $i . '.pdf', $pdf);
        }
    }

    public function cancel(array $voucher): void
    {
        $r = $this->req('PUT', '/ship/v1/shipments/cancel', ['accountNumber' => ['value' => trim((string) $this->c['account'])],
            'trackingNumber' => (string) $voucher['number'], 'deletionControl' => 'DELETE_ALL_PACKAGES', 'emailShipment' => false, 'senderCountryCode' => 'GR']);
        if ($r['status'] !== 200 || (($r['data']['output']['cancelledShipment'] ?? true) === false)) {
            throw new CarrierException('FedEx: η αποστολή δεν ακυρώθηκε' . self::err($r));
        }
    }

    public function labels(array $vouchers): array
    {
        throw new CarrierException('FedEx: η ετικέτα δίνεται μόνο κατά την έκδοση και δεν βρέθηκε αποθηκευμένη· επανεκτυπώστε από το FedEx Ship Manager.');
    }

    /** latestStatusDetail.derivedCode / code → κατάσταση. Όσοι λείπουν θεωρούνται «σε μεταφορά». */
    private const CODES = [
        'OC' => 'created', 'IN' => 'created', 'PU' => 'transit', 'IT' => 'transit', 'AR' => 'transit', 'DP' => 'transit', 'AF' => 'transit', 'OD' => 'out',
        'DL' => 'delivered', 'DE' => 'failed', 'SE' => 'failed', 'CD' => 'failed', 'HL' => 'locker', 'RS' => 'returning', 'CA' => 'cancelled',
    ];

    /** Παρακολούθηση: POST /track/v1/trackingnumbers → output.completeTrackResults[0].trackResults[0] (latestStatusDetail, scanEvents[]). */
    public function track(array $voucher): array
    {
        $no = (string) $voucher['number'];
        $r = $this->req('POST', '/track/v1/trackingnumbers', ['includeDetailedScans' => true, 'trackingInfo' => [['trackingNumberInfo' => ['trackingNumber' => $no]]]]);
        $tr = $r['data']['output']['completeTrackResults'][0]['trackResults'][0] ?? null;
        if ($r['status'] !== 200 || !is_array($tr)) {
            throw new CarrierException("FedEx: η παρακολούθηση του {$no} απέτυχε" . self::err($r));
        }
        if (is_array($tr['error'] ?? null)) {
            throw new CarrierException("FedEx: η παρακολούθηση του {$no} απέτυχε (" . trim(($tr['error']['code'] ?? '') . ' ' . ($tr['error']['message'] ?? '')) . ').');
        }
        $events = [];
        foreach (TrackUtil::list($tr['scanEvents'] ?? []) as $e) {
            if (is_array($e)) {
                $loc = $e['scanLocation'] ?? [];
                $events[] = ['at' => TrackUtil::time($e['date'] ?? null), 'text' => trim((string) ($e['eventDescription'] ?? '')),
                    'place' => implode(', ', array_filter([trim((string) ($loc['city'] ?? '')), trim((string) ($loc['countryCode'] ?? ''))]))];
            }
        }
        $ls = $tr['latestStatusDetail'] ?? [];
        $code = strtoupper(trim((string) ($ls['derivedCode'] ?? $ls['code'] ?? '')));
        $text = trim((string) ($ls['description'] ?? $ls['statusByLocale'] ?? ''));
        $res = TrackUtil::result('unknown', '', null, $events);
        $status = self::CODES[$code] ?? TrackUtil::guess($text) ?? ($events ? 'transit' : 'unknown');
        $at = $res['at'] ?? null;
        foreach (TrackUtil::list($tr['dateAndTimes'] ?? []) as $dt) {
            if ($at === null && is_array($dt) && ($dt['type'] ?? '') === 'ACTUAL_DELIVERY') {
                $at = TrackUtil::time($dt['dateTime'] ?? null);
            }
        }
        return TrackUtil::result($status, $text, $at, $res['events'] ?? []);
    }

    public function test(): string
    {
        $this->token(true);
        return 'Η σύνδεση με τη FedEx λειτουργεί' . (($this->c['env'] ?? '') === 'test' ? ' (περιβάλλον sandbox)' : '') . '.';
    }

    private static function err(array $r): string
    {
        $e = $r['data']['errors'][0] ?? null;
        $m = is_array($e) ? trim(($e['code'] ?? '') . ' ' . ($e['message'] ?? '')) : '';
        return ' (HTTP ' . $r['status'] . ($m !== '' ? ': ' . $m : '') . ').';
    }
}
