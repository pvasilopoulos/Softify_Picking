<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;
use App\Core\Settings;

/**
 * BOX NOW — Partner API (OAuth2 client credentials, JSON).
 * auth: POST /api/v1/auth-sessions · αποστολή: POST /api/v1/delivery-requests ·
 * ετικέτα: GET /api/v1/parcels/{id}/label.pdf · ακύρωση: POST /api/v1/parcels/{id}:cancel
 */
final class BoxNowCarrier implements Carrier, Tracks
{
    public const PRODUCTION = 'https://api-production.boxnow.gr';

    /** Γεγονότα δέματος (events[].type, όπως στη σελίδα παρακολούθησης) → [κατάσταση, περιγραφή]. */
    private const EVENTS = [
        'new' => ['created', 'Καταχωρήθηκε — αναμένεται παράδοση στη BOX NOW'],
        'in-depot' => ['transit', 'Στην αποθήκη της BOX NOW'],
        'accepted-to-locker' => ['transit', 'Παραλήφθηκε από locker — προς τον παραλήπτη'],
        'final-destination' => ['locker', 'Στο locker — αναμένει παραλαβή'],
        'delivered' => ['delivered', 'Παραδόθηκε'],
        'expired' => ['returning', 'Έληξε ο χρόνος παραλαβής — επιστρέφει στον αποστολέα'],
        'accepted-for-return' => ['returning', 'Επιστροφή — προς τον αποστολέα'],
        'returned' => ['returned', 'Επεστράφη στον αποστολέα'],
        'canceled' => ['cancelled', 'Ακυρώθηκε'],
        'cancelled' => ['cancelled', 'Ακυρώθηκε'],
        'missing' => ['failed', 'Δεν βρέθηκε κατά την παραλαβή'],
        'lost' => ['failed', 'Χάθηκε'],
    ];

    /** Κατάσταση δέματος (state) — χρησιμοποιείται μόνο αν δεν υπάρχουν γεγονότα. */
    private const STATES = ['new' => 'created', 'in-transit' => 'transit', 'in-depot' => 'transit', 'wait-for-load' => 'created', 'final-destination' => 'locker', 'in-final-destination' => 'locker',
        'delivered' => 'delivered', 'expired-return' => 'returning', 'returned' => 'returned', 'canceled' => 'cancelled', 'cancelled' => 'cancelled', 'cancelled-return' => 'cancelled',
        'lost' => 'failed', 'missing' => 'failed'];

    private string $base;

    public function __construct(private readonly array $c)
    {
        foreach (['client_id' => 'Client ID', 'client_secret' => 'Client secret', 'origin' => 'Σημείο παραλαβής (origin)'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("BOX NOW: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->base = rtrim(trim((string) ($c['api_url'] ?? '')) ?: self::PRODUCTION, '/');
    }

    private function token(bool $fresh = false): string
    {
        $key = sha1($this->base . '|' . $this->c['client_id']);
        $t = json_decode((string) Settings::meta('boxnow_token'), true);
        if (!$fresh && is_array($t) && ($t['k'] ?? '') === $key && ($t['exp'] ?? 0) > time() + 60) {
            return $t['t'];
        }
        $r = Http::json('POST', $this->base . '/api/v1/auth-sessions', [], ['grant_type' => 'client_credentials', 'client_id' => $this->c['client_id'], 'client_secret' => $this->c['client_secret']]);
        $tok = $r['data']['access_token'] ?? null;
        if ($r['status'] !== 200 || !$tok) {
            throw new CarrierException('BOX NOW: η σύνδεση απέτυχε — ελέγξτε Client ID / secret και τη διεύθυνση API' . self::err($r));
        }
        Settings::setMeta('boxnow_token', json_encode(['t' => $tok, 'exp' => time() + (int) ($r['data']['expires_in'] ?? 3600), 'k' => $key]));
        return $tok;
    }

    /** Κλήση με Bearer token· σε 401 ανανεώνει το token μία φορά. */
    private function request(string $method, string $path, ?array $payload = null, bool $binary = false, int $timeout = 30): array
    {
        for ($try = 0; $try < 2; $try++) {
            $h = ['Authorization: Bearer ' . $this->token($try > 0)];
            if (trim((string) ($this->c['partner_id'] ?? '')) !== '') {
                $h[] = 'X-PartnerID: ' . trim((string) $this->c['partner_id']);
            }
            $r = $binary
                ? Http::send($method, $this->base . $path, array_merge($h, ['Accept: application/pdf'], $payload === null ? [] : ['Content-Type: application/json']), $payload === null ? null : json_encode($payload), $timeout)
                : Http::json($method, $this->base . $path, $h, $payload, $timeout);
            if ($r['status'] !== 401) {
                return $r;
            }
        }
        throw new CarrierException('BOX NOW: δεν επιτρέπεται η πρόσβαση (401).');
    }

    public function create(array $s): array
    {
        $locker = trim((string) $s['locker']);
        if ($locker === '') {
            throw new CarrierException('BOX NOW: η παραγγελία δεν έχει locker (στήλη LOCKER_ID στο SoftOne).');
        }
        $email = trim((string) $s['email']);
        if ($email === '') {
            throw new CarrierException('BOX NOW: λείπει το email του πελάτη (στήλη EMAIL στο Custom SQL του SoftOne).');
        }
        $n = max(1, (int) $s['parcels']);
        $value = max(0.0, (float) $s['value']);
        $cod = round((float) $s['cod'], 2);
        $items = [];
        for ($i = 1; $i <= $n; $i++) {
            $it = ['id' => (string) $i, 'name' => $n > 1 ? "Δέμα {$i}/{$n}" : 'Δέμα', 'value' => self::money($value / $n)];
            if ($s['weight']) {
                $it['weight'] = round((float) $s['weight'] / $n, 2);
            }
            if (($size = (int) ($s['opts']['boxnow_size'] ?? 0) ?: (int) ($this->c['compartment'] ?? 0)) > 0) {
                $it['compartmentSize'] = $size;
            }
            $items[] = $it;
        }
        $origin = ['contactName' => (string) App::config('app.company_name', 'MYS'), 'locationId' => trim((string) $this->c['origin'])];
        if ($ph = self::phone((string) App::config('app.company_phone', ''))) {
            $origin['contactNumber'] = $ph;
        }
        $payload = [
            'orderNumber' => (string) $s['ref'], 'invoiceValue' => self::money($value),
            'paymentMode' => $cod > 0 ? 'cod' : 'prepaid', 'amountToBeCollected' => self::money($cod > 0 ? $cod : 0),
            'allowReturn' => true, 'origin' => $origin,
            'destination' => ['contactNumber' => self::phone((string) $s['phone']) ?? '', 'contactEmail' => $email, 'contactName' => mb_substr((string) $s['name'], 0, 100), 'locationId' => $locker],
            'items' => $items,
        ];
        if (!empty($s['comments'])) {
            $payload['description'] = mb_substr((string) $s['comments'], 0, 200);
        }
        $r = $this->request('POST', '/api/v1/delivery-requests', $payload, false, 45);
        $ids = array_values(array_filter(array_map(static fn($p) => (string) ($p['id'] ?? ''), $r['data']['parcels'] ?? [])));
        if ($r['status'] !== 200 || !$ids) {
            throw new CarrierException('BOX NOW: η αποστολή δεν δημιουργήθηκε' . self::err($r));
        }
        return ['number' => $ids[0], 'parcels' => $ids, 'test' => false, 'ext_id' => (string) ($r['data']['id'] ?? '')];
    }

    public function cancel(array $voucher): void
    {
        foreach ($voucher['parcel_list'] ?? [$voucher['number']] as $id) {
            $r = $this->request('POST', '/api/v1/parcels/' . rawurlencode((string) $id) . ':cancel');
            if ($r['status'] >= 300) {
                throw new CarrierException("BOX NOW: το δέμα {$id} δεν ακυρώθηκε" . self::err($r));
            }
        }
    }

    public function labels(array $vouchers): array
    {
        $ids = [];
        foreach ($vouchers as $v) {
            array_push($ids, ...($v['parcel_list'] ?? [$v['number']]));
        }
        $r = count($ids) === 1
            ? $this->request('GET', '/api/v1/parcels/' . rawurlencode((string) $ids[0]) . '/label.pdf', null, true, 60)
            : $this->request('POST', '/api/v1/labels:search', ['parcelIds' => array_map('strval', $ids), 'paperSize' => 'A6', 'perPage' => 1], true, 60);
        if ($r['status'] !== 200 || !str_starts_with($r['body'], '%PDF')) {
            throw new CarrierException('BOX NOW: δεν επιστράφηκε PDF ετικέτας' . self::err(['status' => $r['status'], 'data' => json_decode($r['body'], true)]));
        }
        return [$r['body']];
    }

    /** Παρακολούθηση: GET /api/v1/parcels?parcelId=… · η κατάσταση βγαίνει από το νεότερο γεγονός (όπως στη δημόσια σελίδα). */
    public function track(array $voucher): array
    {
        $id = (string) $voucher['number'];
        $r = $this->request('GET', '/api/v1/parcels?parcelId=' . rawurlencode($id));
        if ($r['status'] !== 200 || !is_array($r['data'])) {
            throw new CarrierException("BOX NOW: η παρακολούθηση του δέματος {$id} απέτυχε" . self::err($r));
        }
        $p = null;
        foreach (TrackUtil::list($r['data']['data'] ?? []) as $row) {
            if (is_array($row) && ($p === null || (string) ($row['id'] ?? '') === $id)) {
                $p = $row;
            }
        }
        if ($p === null) {
            throw new CarrierException("BOX NOW: το δέμα {$id} δεν βρέθηκε.");
        }
        $events = [];
        foreach (TrackUtil::list($p['events'] ?? []) as $e) {
            if (is_array($e)) {
                $type = strtolower(trim((string) ($e['type'] ?? '')));
                $events[] = ['at' => TrackUtil::time($e['createTime'] ?? null), 'text' => self::EVENTS[$type][1] ?? $type, 'place' => (string) ($e['locationDisplayName'] ?? ''), 'type' => $type];
            }
        }
        $res = TrackUtil::result('unknown', '', null, $events);
        $last = $res['events'][0] ?? null;
        $state = strtolower(trim((string) ($p['state'] ?? '')));
        $status = self::EVENTS[$last['type'] ?? ''][0] ?? self::STATES[$state] ?? 'unknown';
        $text = $last ? $last['text'] . (isset($last['place']) ? ' — ' . $last['place'] : '') : ($state !== '' ? $state : '');
        $out = TrackUtil::result($status, $text, $res['at'] ?? TrackUtil::time($p['updateTime'] ?? null), $res['events'] ?? []);
        foreach ($out['events'] ?? [] as $i => $e) {
            unset($out['events'][$i]['type']);
        }
        return $out;
    }

    public function test(): string
    {
        $this->token(true);
        $r = $this->request('GET', '/api/v1/origins');
        if ($r['status'] !== 200) {
            throw new CarrierException('BOX NOW: συνδέθηκε, αλλά η λίστα σημείων παραλαβής απέτυχε' . self::err($r));
        }
        $list = $r['data']['data'] ?? [];
        $found = array_filter($list, fn($l) => (string) ($l['id'] ?? '') === trim((string) $this->c['origin']));
        return $found
            ? 'Η σύνδεση με το BOX NOW λειτουργεί· το σημείο παραλαβής «' . (reset($found)['name'] ?? $this->c['origin']) . '» βρέθηκε.'
            : 'Η σύνδεση λειτουργεί, αλλά το σημείο παραλαβής «' . $this->c['origin'] . '» δεν βρέθηκε. Διαθέσιμα: ' . implode(', ', array_map(static fn($l) => ($l['id'] ?? '?') . ' ' . ($l['name'] ?? ''), array_slice($list, 0, 8)));
    }

    public static function money(float $v): string
    {
        return number_format(round($v, 2), 2, '.', '');
    }

    /** Τηλέφωνο σε μορφή +30XXXXXXXXXX. */
    public static function phone(string $p): ?string
    {
        $d = preg_replace('/\D/', '', $p);
        if ($d === '') {
            return null;
        }
        $d = preg_replace('/^00/', '', $d);
        return '+' . (strlen($d) === 10 ? '30' . $d : $d);
    }

    private static function err(array $r): string
    {
        $d = $r['data'] ?? null;
        $msg = is_array($d) ? trim(($d['code'] ?? '') . ' ' . ($d['message'] ?? $d['error'] ?? $d['title'] ?? '')) : '';
        return ' (HTTP ' . $r['status'] . ($msg !== '' ? ': ' . $msg : '') . ').';
    }
}
