<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;

/**
 * Skroutz Last Mile (Skroutz Point) — REST JSON, Authorization: Bearer <API key>.
 * Η διεύθυνση API δίνεται από τη Skroutz μαζί με το κλειδί (staging: https://staging-api.skroutzdelivery.gr).
 * POST /api/v1/shipping_order · GET /api/v1/shipping_order/voucher/{tracking} · DELETE /api/v1/shipping_order/{order}
 */
final class SkroutzCarrier implements Carrier, Tracks
{
    private string $base;

    public function __construct(private readonly array $c)
    {
        foreach (['api_url' => 'Διεύθυνση API', 'api_key' => 'API key', 'pickup_location' => 'Κωδικός σημείου παραλαβής'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("Skroutz Last Mile: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->base = rtrim(trim((string) $c['api_url']), '/');
    }

    private function req(string $method, string $path, ?array $payload = null, bool $binary = false, int $timeout = 45): array
    {
        $h = ['Authorization: Bearer ' . trim((string) $this->c['api_key'])];
        $r = $binary ? Http::send($method, $this->base . $path, array_merge($h, ['Accept: application/pdf']), null, $timeout) : Http::json($method, $this->base . $path, $h, $payload, $timeout);
        if ($r['status'] === 401 || $r['status'] === 403) {
            throw new CarrierException("Skroutz Last Mile: το API key δεν έγινε δεκτό (HTTP {$r['status']}).");
        }
        return $r;
    }

    public function create(array $s): array
    {
        $point = trim((string) $s['locker']);
        if ($point === '') {
            throw new CarrierException('Skroutz Last Mile: η παραγγελία δεν έχει Skroutz Point (στήλη LOCKER_ID στο SoftOne).');
        }
        if ((float) $s['cod'] > 0) {
            throw new CarrierException('Skroutz Last Mile: δεν υποστηρίζεται αντικαταβολή σε Skroutz Point.');
        }
        $payload = [
            'customer_reference' => (string) $s['ref'], 'is_return' => false, 'number_of_parcels' => max(1, (int) $s['parcels']),
            'pickup_location_code' => trim((string) $this->c['pickup_location']), 'pickup_notes' => mb_substr((string) ($s['comments'] ?? ''), 0, 200),
            'recipient_name' => mb_substr((string) $s['name'], 0, 100), 'recipient_phone' => BoxNowCarrier::phone((string) $s['phone']) ?? '',
            'sender_phone' => BoxNowCarrier::phone((string) App::config('app.company_phone', '')) ?? '', 'skroutz_point_id' => $point,
            'weight' => max(0.5, round((float) ($s['weight'] ?: 0.5), 2)),
        ];
        $r = $this->req('POST', '/api/v1/shipping_order', $payload, false, 60);
        $d = $r['data'] ?? [];
        $ids = array_values(array_filter(array_map('strval', (array) ($d['tracking_ids'] ?? []))));
        if ($r['status'] >= 300 || empty($d['success']) || !$ids) {
            throw new CarrierException('Skroutz Last Mile: η αποστολή δεν δημιουργήθηκε' . self::err($r));
        }
        return ['number' => $ids[0], 'parcels' => $ids, 'test' => false, 'ext_id' => (string) ($d['order_id'] ?? '')];
    }

    public function cancel(array $voucher): void
    {
        $id = trim((string) ($voucher['ext_id'] ?? ''));
        if ($id === '') {
            throw new CarrierException('Skroutz Last Mile: λείπει ο κωδικός παραγγελίας αποστολής· ακυρώστε την από το portal της Skroutz.');
        }
        $r = $this->req('DELETE', '/api/v1/shipping_order/' . rawurlencode($id));
        if ($r['status'] >= 300 || (is_array($r['data']) && array_key_exists('success', $r['data']) && !$r['data']['success'])) {
            throw new CarrierException('Skroutz Last Mile: η αποστολή δεν ακυρώθηκε' . self::err($r));
        }
    }

    public function labels(array $vouchers): array
    {
        $paper = ($this->c['paper'] ?? '') === 'A4' ? 'A4' : 'thermal';
        $pdfs = [];
        foreach ($vouchers as $v) {
            foreach ($v['parcel_list'] ?? [$v['number']] as $id) {
                $r = $this->req('GET', '/api/v1/shipping_order/voucher/' . rawurlencode((string) $id) . '?direct_download=true&paper_size=' . $paper, null, true, 60);
                if ($r['status'] !== 200 || !str_starts_with($r['body'], '%PDF')) {
                    throw new CarrierException("Skroutz Last Mile: δεν επιστράφηκε PDF για το {$id} (HTTP {$r['status']}).");
                }
                $pdfs[] = $r['body'];
            }
        }
        return $pdfs;
    }

    /** status_description → [κατάσταση, περιγραφή]. */
    private const STATUSES = [
        'awaiting_pickup' => ['created', 'Αναμένει παραλαβή από τον courier'],
        'picked_up' => ['transit', 'Παραλήφθηκε'],
        'assigned_to_courier_for_delivery' => ['out', 'Σε διανομή'],
        'assigned_to_courier_fro_delivery' => ['out', 'Σε διανομή'],
        'at_locker' => ['locker', 'Στο Skroutz Point — αναμένει παραλαβή'],
        'delivered' => ['delivered', 'Παραδόθηκε'],
        'attempted_delivery' => ['failed', 'Ανεπιτυχής απόπειρα παράδοσης'],
        'recipient_rejected' => ['failed', 'Ο παραλήπτης αρνήθηκε την παραλαβή'],
        'lost_or_damaged' => ['failed', 'Χάθηκε ή καταστράφηκε'],
        'returning_to_sender' => ['returning', 'Επιστρέφει στον αποστολέα'],
        'returned_to_sender' => ['returned', 'Επεστράφη στον αποστολέα'],
        'cancelled' => ['cancelled', 'Ακυρώθηκε'],
        'canceled' => ['cancelled', 'Ακυρώθηκε'],
    ];

    /** Παρακολούθηση: GET /api/v1/shipment/track/{tracking_id} → τρέχουσα κατάσταση (χωρίς ιστορικό κινήσεων). */
    public function track(array $voucher): array
    {
        $id = (string) $voucher['number'];
        $r = $this->req('GET', '/api/v1/shipment/track/' . rawurlencode($id));
        $d = $r['data'];
        if ($r['status'] !== 200 || !is_array($d) || (array_key_exists('success', $d) && !$d['success'])) {
            $m = is_array($d) ? trim((string) ($d['error_description'] ?? '')) : '';
            throw new CarrierException("Skroutz Last Mile: η παρακολούθηση του {$id} απέτυχε" . ($m !== '' ? " (HTTP {$r['status']}: {$m})." : self::err($r)));
        }
        $raw = strtolower(trim((string) ($d['status_description'] ?? '')));
        [$status, $label] = self::STATUSES[$raw] ?? [TrackUtil::guess(str_replace('_', ' ', $raw)) ?? 'unknown', $raw];
        $notes = trim((string) ($d['courier_notes'] ?? ''));
        $at = TrackUtil::time($status === 'delivered' ? ($d['delivered_at'] ?? $d['updated_at'] ?? null) : ($d['updated_at'] ?? null));
        return TrackUtil::result($status, $label . ($notes !== '' ? ' — ' . $notes : ''), $at);
    }

    public function test(): string
    {
        $r = $this->req('GET', '/mapwidget/list_all');
        if ($r['status'] !== 200) {
            throw new CarrierException('Skroutz Last Mile: η δοκιμαστική κλήση απέτυχε' . self::err($r));
        }
        $n = is_array($r['data']) ? count($r['data']['data'] ?? $r['data']) : 0;
        return "Η σύνδεση με το Skroutz Last Mile λειτουργεί ({$n} Skroutz Points).";
    }

    private static function err(array $r): string
    {
        $d = $r['data'] ?? null;
        $m = is_array($d) ? (string) ($d['message'] ?? $d['error'] ?? (is_array($d['errors'] ?? null) ? json_encode($d['errors'], JSON_UNESCAPED_UNICODE) : '')) : '';
        return ' (HTTP ' . $r['status'] . ($m !== '' ? ': ' . mb_substr($m, 0, 200) : '') . ').';
    }
}
