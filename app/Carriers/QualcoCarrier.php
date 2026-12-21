<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;

/**
 * Courier Center και Ταχυδέμα — ίδια πλατφόρμα (Qualco «Deliverd»), JSON REST, μόνο POST.
 * Κάθε σώμα έχει Context {UserAlias, CredentialValue, ApiKey}. Επιτυχία: Result = Success (ή PartialSuccess).
 * Shipment → ShipmentNumber · Voucher → base64 PDF · Shipment/Void → ακύρωση · Tracking → ιστορικό.
 */
final class QualcoCarrier implements Carrier, Tracks
{
    public const URLS = [
        'COURIERCENTER' => 'https://platform.courier.gr/ccservice/api',
        'TAXYDEMA'      => 'https://taxydema-prod.qualco.eu/txdservice/api',
    ];

    private string $base;
    private string $name;

    public function __construct(private readonly string $code, private readonly array $c)
    {
        $this->name = Carriers::name($code);
        foreach (['username' => 'Username', 'password' => 'Password', 'api_key' => 'API key', 'account' => 'Κωδικός λογαριασμού'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("{$this->name}: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->base = rtrim(trim((string) ($c['api_url'] ?? '')) ?: self::URLS[$code], '/');
    }

    private function call(string $path, array $body, int $timeout = 45): array
    {
        $ctx = ['UserAlias' => $this->c['username'], 'CredentialValue' => $this->c['password'], 'ApiKey' => $this->c['api_key']];
        $payload = ['Context' => $ctx] + ($this->code === 'TAXYDEMA' ? ['DataCulture' => 'el-GR'] : []) + $body;
        $r = Http::json('POST', $this->base . '/' . $path, [], $payload, $timeout);
        $d = $r['data'];
        if (!is_array($d)) {
            throw new CarrierException("{$this->name}: μη αναμενόμενη απάντηση (HTTP {$r['status']}).");
        }
        $res = (string) ($d['Result'] ?? '');
        if ($r['status'] >= 300 || !in_array($res, ['Success', 'PartialSuccess'], true)) {
            $errs = $d['Errors'] ?? [];
            $errs = isset($errs['Message']) || isset($errs['Code']) ? [$errs] : (array) $errs;
            $msg = implode(' · ', array_filter(array_map(static fn($e) => is_array($e) ? trim(($e['Code'] ?? '') . ' ' . ($e['Message'] ?? $e['ErrorMessage'] ?? $e['Description'] ?? '')) : (string) $e, $errs)));
            throw new CarrierException("{$this->name}: " . ($msg ?: "αποτυχία ({$res}, HTTP {$r['status']})."));
        }
        return $d;
    }

    private function account(): array
    {
        $acc = trim((string) $this->c['account']);
        return $this->code === 'TAXYDEMA' ? ['Code' => $acc] : ['CarrierBillingAccount' => $acc];
    }

    public function create(array $s): array
    {
        $n = max(1, min(150, (int) $s['parcels']));
        $w = max(0.5, round((float) ($s['weight'] ?: 0.5) / $n, 2));
        [, $mobile] = AcsCarrier::phones((string) $s['phone']);
        $phone = preg_replace('/\D/', '', (string) $s['phone']);
        $items = [];
        for ($i = 1; $i <= $n; $i++) {
            $it = ['GoodsType' => 'NoDocs', 'Weight' => ['Unit' => 'kg', 'Value' => $w]];
            if ($this->code === 'TAXYDEMA') {
                $it += ['Reference1' => (string) $s['ref'], 'Description' => 'Δέμα ' . $i];
            }
            $items[] = $it;
        }
        $consignee = [
            'CompanyName' => self::cut($s['name']), 'ContactName' => self::cut($s['name']), 'Address' => self::cut($s['address']),
            'City' => self::cut($s['city']), 'ZipCode' => mb_substr(preg_replace('/\s/', '', (string) $s['zip']), 0, 11), 'Country' => $s['country'] ?: 'GR',
            'Phone1' => $phone, 'Mobile1' => $mobile ?? $phone, 'Email' => (string) ($s['email'] ?? ''), 'Reference' => (string) $s['ref'],
        ];
        if ($this->code === 'TAXYDEMA') {
            $consignee['Area'] = self::cut($s['city']);
        }
        $body = [
            'ShipmentDate' => AcsCarrier::pickupDate(), 'Description' => mb_substr('Παραγγελία ' . $s['ref'], 0, 122),
            'Comments' => mb_substr((string) ($s['comments'] ?? ''), 0, 200), 'CustomerReference' => mb_substr((string) $s['ref'], 0, 48),
            'Requestor' => $this->account(), 'Shipper' => $this->account(), 'Consignee' => $consignee,
            'BillTo' => $this->code === 'TAXYDEMA' ? 'requestor' : 'Requestor', 'GenerateReturnAWB' => false,
            'Reference1' => (string) $s['findoc'], 'Items' => $items,
        ];
        $cod = round((float) $s['cod'], 2);
        if ($cod > 0) {
            $c = ['Type' => 'cash', 'Amount' => ['Currency' => 'EUR', 'Value' => $cod], 'Comments' => (string) $s['ref']];
            if ($this->code === 'TAXYDEMA') {
                $c['CODReturnTo'] = 'requestor';
            }
            $body['CODs'] = [$c];
        }
        $d = $this->call('Shipment', $body, 60);
        $main = trim((string) ($d['ShipmentNumber'] ?? ''));
        if ($main === '') {
            throw new CarrierException("{$this->name}: δεν επιστράφηκε αριθμός αποστολής.");
        }
        $all = array_values(array_unique(array_filter(array_merge([$main], array_map('strval', (array) ($d['TrackingNumbers'] ?? []))))));
        return ['number' => $main, 'parcels' => $all, 'test' => false];
    }

    public function cancel(array $voucher): void
    {
        $this->call('Shipment/Void', ['ShipmentNumber' => (string) $voucher['number']]);
    }

    public function labels(array $vouchers): array
    {
        $tpl = trim((string) ($this->c['template'] ?? '')) ?: 'singlepdf_100x150';
        $pdfs = [];
        foreach (array_chunk(array_column($vouchers, 'number'), 60) as $chunk) {
            $d = $this->call('Voucher', ['ShipmentNumber' => implode(',', $chunk), 'VoucherFormat' => 'PDF', 'Template' => $tpl], 60);
            $pdf = base64_decode((string) ($d['Voucher'] ?? ''), true);
            if ($pdf === false || !str_starts_with($pdf, '%PDF')) {
                throw new CarrierException("{$this->name}: δεν επιστράφηκε PDF ετικέτας.");
            }
            $pdfs[] = $pdf;
        }
        return $pdfs;
    }

    /**
     * Παρακολούθηση: POST Tracking {Identifier} → TrackingList[] {Type, ExecutedOn, Note, StationName, PODConsigneeName}.
     * Type «POD» = παράδοση· οι υπόλοιπες κινήσεις αναγνωρίζονται από το κείμενο (Note).
     */
    public function track(array $voucher): array
    {
        $no = (string) $voucher['number'];
        $d = $this->call('Tracking', ['Identifier' => $no]);
        $list = $d['TrackingList'] ?? $d['Trackings'] ?? $d['Tracking'] ?? [];
        $list = is_array($list) && (isset($list['Type']) || isset($list['ExecutedOn']) || isset($list['Note'])) ? [$list] : TrackUtil::list($list);
        $events = [];
        foreach ($list as $e) {
            if (!is_array($e)) {
                continue;
            }
            $type = strtoupper(trim((string) ($e['Type'] ?? '')));
            $note = trim((string) ($e['Note'] ?? $e['Description'] ?? ''));
            $who = trim((string) ($e['PODConsigneeName'] ?? ''));
            $events[] = ['at' => TrackUtil::time($e['ExecutedOn'] ?? null), 'text' => ($note ?: $type) . ($type === 'POD' && $who !== '' ? " ({$who})" : ''),
                'place' => (string) ($e['StationName'] ?? ''), 'type' => $type, 'note' => $note];
        }
        $r = TrackUtil::result('unknown', '', null, $events);
        $last = $r['events'][0] ?? null;
        if ($last === null) {
            return TrackUtil::result('created', 'Δεν υπάρχουν κινήσεις ακόμη.', null);
        }
        $g = TrackUtil::guess($last['note']) ?? TrackUtil::guess($last['type']);
        $status = $last['type'] === 'POD' ? (in_array($g, ['returned', 'returning'], true) ? 'returned' : 'delivered') : ($g ?? 'transit');
        $out = TrackUtil::result($status, $last['text'], $r['at'] ?? null, $r['events'] ?? []);
        foreach ($out['events'] ?? [] as $i => $e) {
            unset($out['events'][$i]['type'], $out['events'][$i]['note']);
        }
        return $out;
    }

    public function test(): string
    {
        // Δεν υπάρχει ειδική κλήση ελέγχου: αναζήτηση ανύπαρκτης αποστολής· σφάλμα πιστοποίησης = λάθος στοιχεία
        try {
            $this->call('Tracking', ['Identifier' => '0000000000']);
        } catch (CarrierException $e) {
            if (preg_match('/auth|credential|apikey|api key|unauthor|πιστοπ|κωδικ/iu', $e->getMessage())) {
                throw $e;
            }
            return "Η σύνδεση με {$this->name} λειτουργεί (η δοκιμαστική αναζήτηση απάντησε: " . mb_substr($e->getMessage(), 0, 120) . ').';
        }
        return "Η σύνδεση με {$this->name} λειτουργεί.";
    }

    private static function cut(mixed $v): string
    {
        return mb_substr(trim((string) $v), 0, 35);
    }
}
