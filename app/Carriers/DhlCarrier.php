<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;

/**
 * DHL Express — MyDHL API (REST, Basic auth με API key / secret).
 * POST /shipments → shipmentTrackingNumber + documents[].content (PDF base64). Δεν υπάρχει ακύρωση αποστολής στο API:
 * ένα voucher που δεν παραδόθηκε στη DHL απλώς δεν χρεώνεται· η ακύρωση εδώ σημαίνει μόνο ακύρωση του pickup, αν κλείστηκε.
 */
final class DhlCarrier implements Carrier, Tracks
{
    public const PROD = 'https://express.api.dhl.com/mydhlapi';
    public const TEST = 'https://express.api.dhl.com/mydhlapi/test';

    private string $base;

    public function __construct(private readonly array $c)
    {
        foreach (['api_key' => 'API key', 'api_secret' => 'API secret', 'account' => 'Αριθμός λογαριασμού DHL', 'sender_zip' => 'Τ.Κ. αποστολέα', 'sender_city' => 'Πόλη αποστολέα'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("DHL Express: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->base = ($c['env'] ?? '') === 'test' ? self::TEST : self::PROD;
    }

    private function req(string $method, string $path, ?array $payload = null, int $timeout = 60): array
    {
        $h = ['Authorization: Basic ' . base64_encode($this->c['api_key'] . ':' . $this->c['api_secret']), 'Plugin-Name: Softify Picking', 'Plugin-Version: 2'];
        $r = Http::json($method, $this->base . $path, $h, $payload, $timeout);
        if ($r['status'] === 401) {
            throw new CarrierException('DHL Express: τα στοιχεία API δεν έγιναν δεκτά (401).');
        }
        return $r;
    }

    public function create(array $s): array
    {
        $n = max(1, (int) $s['parcels']);
        $w = max(0.5, round((float) ($s['weight'] ?: 0.5) / $n, 2));
        [$L, $W, $H] = array_map('intval', explode('x', (string) ($this->c['box'] ?? '') ?: '30x20x10') + [30, 20, 10]);
        $packages = [];
        for ($i = 1; $i <= $n; $i++) {
            $packages[] = ['weight' => $w, 'dimensions' => ['length' => $L ?: 30, 'width' => $W ?: 20, 'height' => $H ?: 10], 'customerReferences' => [['value' => (string) $s['ref'], 'typeCode' => 'CU']]];
        }
        $company = (string) App::config('app.company_name', 'ESHOP');
        $country = strtoupper((string) ($s['country'] ?: 'GR'));
        $payload = [
            'plannedShippingDateAndTime' => date('Y-m-d\TH:i:s') . ' GMT' . date('P'),
            'pickup' => ['isRequested' => false],
            'productCode' => trim((string) ($this->c['product'] ?? '')) ?: ($country === 'GR' ? 'N' : 'U'),
            'accounts' => [['typeCode' => 'shipper', 'number' => trim((string) $this->c['account'])]],
            'customerDetails' => [
                'shipperDetails' => [
                    'postalAddress' => ['postalCode' => trim((string) $this->c['sender_zip']), 'cityName' => trim((string) $this->c['sender_city']), 'countryCode' => 'GR', 'addressLine1' => mb_substr((string) App::config('app.company_address', '') ?: $company, 0, 45)],
                    'contactInformation' => ['phone' => (string) App::config('app.company_phone', '') ?: '0000000000', 'companyName' => mb_substr($company, 0, 100), 'fullName' => mb_substr($company, 0, 255)],
                ],
                'receiverDetails' => [
                    'postalAddress' => ['postalCode' => preg_replace('/\s/', '', (string) $s['zip']), 'cityName' => mb_substr((string) $s['city'], 0, 45), 'countryCode' => $country, 'addressLine1' => mb_substr((string) $s['address'], 0, 45)],
                    'contactInformation' => array_filter(['phone' => (string) $s['phone'] ?: '0000000000', 'companyName' => mb_substr((string) $s['name'], 0, 100), 'fullName' => mb_substr((string) $s['name'], 0, 255), 'email' => $s['email'] ?? null]),
                ],
            ],
            'content' => [
                'packages' => $packages, 'isCustomsDeclarable' => false, 'description' => mb_substr('Order ' . $s['ref'], 0, 70),
                'incoterm' => 'DAP', 'unitOfMeasurement' => 'metric', 'declaredValue' => round((float) $s['value'], 2), 'declaredValueCurrency' => 'EUR',
            ],
            'outputImageProperties' => ['encodingFormat' => 'pdf', 'imageOptions' => [['typeCode' => 'label', 'isRequested' => true]]],
        ];
        $r = $this->req('POST', '/shipments', $payload, 90);
        $d = $r['data'] ?? [];
        $no = trim((string) ($d['shipmentTrackingNumber'] ?? ''));
        if ($r['status'] !== 201 || $no === '') {
            throw new CarrierException('DHL Express: η αποστολή δεν δημιουργήθηκε' . self::err($r));
        }
        $pdfs = [];
        foreach ($d['documents'] ?? [] as $doc) {
            $b = base64_decode((string) ($doc['content'] ?? ''), true);
            if ($b !== false && str_starts_with($b, '%PDF')) {
                $pdfs[] = $b;
            }
        }
        self::cacheLabels($no, $pdfs);
        $pk = array_values(array_filter(array_map(static fn($p) => (string) ($p['trackingNumber'] ?? ''), $d['packages'] ?? [])));
        return ['number' => $no, 'parcels' => $pk ?: [$no], 'test' => false, 'ext_id' => (string) ($d['dispatchConfirmationNumber'] ?? '')];
    }

    /** Η DHL επιστρέφει την ετικέτα μόνο στη δημιουργία: φυλάσσεται εκεί όπου τη βρίσκει το Carriers::labelPdfs. */
    private static function cacheLabels(string $no, array $pdfs): void
    {
        $dir = \App\Core\Tenant::dir() . '/labels';
        is_dir($dir) || mkdir($dir, 0775, true);
        foreach ($pdfs as $i => $pdf) {
            file_put_contents($dir . '/' . preg_replace('/[^\w\-]/', '_', 'DHL_' . $no) . '_' . $i . '.pdf', $pdf);
        }
    }

    public function cancel(array $voucher): void
    {
        $pickup = trim((string) ($voucher['ext_id'] ?? ''));
        if ($pickup !== '') {
            $r = $this->req('DELETE', '/pickups/' . rawurlencode($pickup) . '?requestorName=' . rawurlencode((string) App::config('app.company_name', 'ESHOP')) . '&reason=001');
            if ($r['status'] >= 300) {
                throw new CarrierException('DHL Express: το pickup δεν ακυρώθηκε' . self::err($r));
            }
        }
        // Χωρίς pickup δεν χρειάζεται κλήση: η αποστολή που δεν παραδίδεται στη DHL δεν χρεώνεται.
    }

    public function labels(array $vouchers): array
    {
        throw new CarrierException('DHL Express: η ετικέτα δίνεται μόνο κατά την έκδοση και δεν βρέθηκε αποθηκευμένη· επανεκτυπώστε από το MyDHL+.');
    }

    /** Κωδικοί γεγονότων DHL (events[].typeCode). Όσοι λείπουν θεωρούνται «σε μεταφορά». */
    private const EVENTS = [
        'OK' => 'delivered', 'WC' => 'out', 'CC' => 'locker', 'RT' => 'returning',
        'NH' => 'failed', 'BA' => 'failed', 'RD' => 'failed', 'CM' => 'failed', 'MD' => 'failed', 'CA' => 'failed', 'OH' => 'failed',
    ];

    /** Παρακολούθηση: GET /shipments/{αριθμός}/tracking → shipments[0].events[] {date, time, GMTOffset, typeCode, description, serviceArea[]}. */
    public function track(array $voucher): array
    {
        $no = (string) $voucher['number'];
        $r = $this->req('GET', '/shipments/' . rawurlencode($no) . '/tracking?trackingView=all-checkpoints&levelOfDetail=all');
        $sh = $r['data']['shipments'][0] ?? null;
        if ($r['status'] !== 200 || !is_array($sh)) {
            throw new CarrierException("DHL Express: η παρακολούθηση του {$no} απέτυχε" . self::err($r));
        }
        $events = [];
        foreach (TrackUtil::list($sh['events'] ?? []) as $e) {
            if (!is_array($e)) {
                continue;
            }
            $off = trim((string) ($e['GMTOffset'] ?? ''));
            $when = trim(($e['date'] ?? '') . 'T' . ($e['time'] ?? '00:00:00'), 'T') . (preg_match('/^[+\-]\d{2}:?\d{2}$/', $off) ? $off : '');
            $area = $e['serviceArea'][0]['description'] ?? '';
            $events[] = ['at' => TrackUtil::time(($e['date'] ?? '') !== '' ? $when : null), 'text' => trim((string) ($e['description'] ?? '')) ?: (string) ($e['typeCode'] ?? ''),
                'place' => (string) $area, 'code' => strtoupper(trim((string) ($e['typeCode'] ?? '')))];
        }
        $res = TrackUtil::result('unknown', '', null, $events);
        $last = $res['events'][0] ?? null;
        $status = $last === null ? 'created' : (self::EVENTS[$last['code']] ?? TrackUtil::guess($last['text']) ?? 'transit');
        $out = TrackUtil::result($status, $last['text'] ?? 'Δεν υπάρχουν κινήσεις ακόμη.', $res['at'] ?? null, $res['events'] ?? []);
        foreach ($out['events'] ?? [] as $i => $e) {
            unset($out['events'][$i]['code']);
        }
        return $out;
    }

    public function test(): string
    {
        $r = $this->req('GET', '/address-validate?type=delivery&countryCode=GR&postalCode=' . rawurlencode(trim((string) $this->c['sender_zip'])) . '&cityName=' . rawurlencode(trim((string) $this->c['sender_city'])));
        if ($r['status'] !== 200) {
            throw new CarrierException('DHL Express: η δοκιμαστική κλήση απέτυχε' . self::err($r));
        }
        return 'Η σύνδεση με τη DHL Express λειτουργεί' . (($this->c['env'] ?? '') === 'test' ? ' (περιβάλλον test)' : '') . '.';
    }

    private static function err(array $r): string
    {
        $d = $r['data'] ?? null;
        $m = is_array($d) ? trim((string) ($d['detail'] ?? $d['message'] ?? $d['title'] ?? '')) : '';
        if (is_array($d) && !empty($d['additionalDetails'])) {
            $m .= ' — ' . implode('; ', array_map('strval', array_slice((array) $d['additionalDetails'], 0, 3)));
        }
        return ' (HTTP ' . $r['status'] . ($m !== '' ? ': ' . mb_substr($m, 0, 300) : '') . ').';
    }
}
