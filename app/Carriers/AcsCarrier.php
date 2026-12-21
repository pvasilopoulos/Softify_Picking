<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;

/**
 * ACS Courier — REST Web Services (ACSAutoRest, έκδοση Ιουνίου 2024).
 * Όλες οι κλήσεις: POST στο ίδιο URL, header ACSApiKey, σώμα {ACSAlias, ACSInputParameters}.
 * Σημαντικό: στο τέλος της ημέρας εκδίδεται λίστα παραλαβής (pickupList), αλλιώς τα barcodes δεν αναγνωρίζονται.
 */
final class AcsCarrier implements Carrier, Tracks
{
    public const URL = 'https://webservices.acscourier.net/ACSRestServices/api/ACSAutoRest';

    public function __construct(private readonly array $c)
    {
        foreach (['api_key' => 'API key', 'company_id' => 'Company ID', 'company_password' => 'Company password', 'user_id' => 'User ID', 'user_password' => 'User password', 'billing_code' => 'κωδικός χρέωσης'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("ACS: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
    }

    /** Κλήση μιας διαδικασίας ACS· επιστρέφει το ACSOutputResponce. */
    public function call(string $alias, array $params, int $timeout = 30): array
    {
        $auth = ['Company_ID' => $this->c['company_id'], 'Company_Password' => $this->c['company_password'], 'User_ID' => $this->c['user_id'], 'User_Password' => $this->c['user_password']];
        $r = Http::json('POST', self::URL, ['ACSApiKey: ' . $this->c['api_key']], ['ACSAlias' => $alias, 'ACSInputParameters' => $auth + $params], $timeout);
        if ($r['status'] === 403) {
            throw new CarrierException('ACS: το API key δεν έγινε δεκτό (403). Ελέγξτε το key και ότι η IP του server είναι εγκεκριμένη από την ACS.');
        }
        if ($r['status'] === 406) {
            throw new CarrierException('ACS: πάρα πολλές ταυτόχρονες κλήσεις (406). Δοκιμάστε ξανά σε λίγο.');
        }
        $d = $r['data'];
        if ($r['status'] !== 200 || !is_array($d)) {
            throw new CarrierException("ACS: μη αναμενόμενη απάντηση (HTTP {$r['status']}).");
        }
        if (!empty($d['ACSExecution_HasError'])) {
            throw new CarrierException('ACS: ' . trim((string) ($d['ACSExecutionErrorMessage'] ?? 'σφάλμα εκτέλεσης')));
        }
        $out = $d['ACSOutputResponce'] ?? $d['ACSOutputResponse'] ?? [];
        $err = trim((string) ($out['ACSValueOutput'][0]['Error_Message'] ?? $out['ACSValueOutput'][0]['error_message'] ?? ''));
        if ($err !== '') {
            throw new CarrierException('ACS: ' . $err);
        }
        return $out;
    }

    public function create(array $s): array
    {
        [$street, $no] = self::splitAddress((string) $s['address']);
        [$phone, $mobile] = self::phones((string) $s['phone']);
        $parcels = max(1, (int) $s['parcels']);
        $products = [];
        $station = null;
        $branch = 1;
        if (preg_match('/^\s*([Α-ΩA-Z]{2})[\s\-\/:]*(\d{1,4})\s*$/u', mb_strtoupper((string) $s['locker']), $m)) {
            // ACS Smart Point: κωδικός περιοχής + κωδικός σημείου (από τη μέθοδο ACS_Stations)
            [$station, $branch] = [$m[1], (int) $m[2]];
            if ($parcels > 1) {
                throw new CarrierException('ACS: αποστολή σε Smart Point γίνεται μόνο με 1 δέμα.');
            }
            if ($mobile === null) {
                throw new CarrierException('ACS: για Smart Point χρειάζεται κινητό τηλέφωνο παραλήπτη.');
            }
        }
        $cod = round((float) $s['cod'], 2);
        // Υπηρεσίες από το SoftOne (AcsServices), χωρίς το COD που ορίζεται από το ποσό αντικαταβολής
        foreach (array_filter(array_map('trim', explode(',', strtoupper((string) ($s['opts']['acs_services'] ?? ''))))) as $svc) {
            if ($svc !== 'COD' && preg_match('/^[A-Z0-9]{1,6}$/', $svc)) {
                $products[] = $svc;
            }
        }
        if ($cod > 0) {
            $products[] = 'COD';
            if ($station !== null && trim((string) $s['email']) === '') {
                throw new CarrierException('ACS: για Smart Point με αντικαταβολή χρειάζεται email παραλήπτη.');
            }
        }
        $out = $this->call('ACS_Create_Voucher', [
            'Pickup_Date' => self::pickupDate(), 'Sender' => mb_substr((string) App::config('app.company_name', 'ESHOP'), 0, 40),
            'Recipient_Name' => mb_substr((string) $s['name'], 0, 60), 'Recipient_Address' => $street, 'Recipient_Address_Number' => $no,
            'Recipient_Zipcode' => preg_replace('/\D/', '', (string) $s['zip']), 'Recipient_Region' => (string) $s['city'],
            'Recipient_Phone' => $phone, 'Recipient_Cell_Phone' => $mobile, 'Recipient_Floor' => null, 'Recipient_Company_Name' => null,
            'Recipient_Country' => $s['country'] ?: 'GR', 'Acs_Station_Destination' => $station, 'Acs_Station_Branch_Destination' => $branch,
            'Billing_Code' => $this->c['billing_code'], 'Charge_Type' => 2, 'Cost_Center_Code' => null,
            'Item_Quantity' => $parcels, 'Weight' => max(0.5, round((float) ($s['weight'] ?: 0.5), 2)),
            'Dimension_X_In_Cm' => null, 'Dimension_Y_in_Cm' => null, 'Dimension_Z_in_Cm' => null,
            'Cod_Ammount' => $cod > 0 ? $cod : null, 'Cod_Payment_Way' => $cod > 0 ? (int) ($s['opts']['acs_cod_way'] ?? 0) : null,
            'Acs_Delivery_Products' => $products ? implode(',', $products) : null, 'Insurance_Ammount' => null,
            'Delivery_Notes' => $s['comments'] ? mb_substr((string) $s['comments'], 0, 200) : null, 'Appointment_Until_Time' => null,
            'Recipient_Email' => $s['email'] ?: null, 'Reference_Key1' => (string) $s['ref'], 'Reference_Key2' => (string) $s['findoc'],
            'With_Return_Voucher' => null, 'Content_Type_ID' => null, 'Language' => 'GR',
        ], 45);
        $main = trim((string) ($out['ACSValueOutput'][0]['Voucher_No'] ?? ''));
        if ($main === '') {
            throw new CarrierException('ACS: δεν επιστράφηκε αριθμός voucher.');
        }
        $all = [$main];
        if ($parcels > 1) {
            try {
                $sub = $this->call('ACS_Get_Multipart_Vouchers', ['Language' => 'GR', 'Main_Voucher_No' => $main]);
                foreach ($sub['ACSTableOutput']['Table_Data'] ?? [] as $row) {
                    if ($n = trim((string) ($row['MultiPart_Voucher_No'] ?? ''))) {
                        $all[] = $n;
                    }
                }
            } catch (CarrierException) {
                // οι υπο-αριθμοί είναι μόνο πληροφοριακοί· τυπώνονται ούτως ή άλλως μαζί με το κύριο voucher
            }
        }
        return ['number' => $main, 'parcels' => $all, 'test' => false];
    }

    public function cancel(array $voucher): void
    {
        // Η διαγραφή του κύριου voucher διαγράφει και τα συνοδευτικά. Δεν επιτρέπεται μετά τη λίστα παραλαβής.
        $this->call('ACS_Delete_Voucher', ['Language' => 'GR', 'Voucher_No' => $voucher['number']]);
    }

    public function labels(array $vouchers): array
    {
        $pdfs = [];
        foreach (array_chunk(array_column($vouchers, 'number'), 10) as $chunk) {
            $out = $this->call('ACS_Print_Voucher_V2', ['Voucher_No' => implode(',', $chunk), 'Language' => 'GR',
                'Print_Type' => (int) ($this->c['print_type'] ?? 1) === 2 ? 2 : 1, 'Start_Position' => 1], 60);
            array_push($pdfs, ...self::findPdfs($out));
        }
        if (!$pdfs) {
            throw new CarrierException('ACS: δεν επιστράφηκε PDF ετικέτας.');
        }
        return $pdfs;
    }

    /** Λόγοι μη παράδοσης (non_delivery_reason_code) που δεν είναι αποτυχία: καθ' οδόν, νέα ημερομηνία, παραλαβή από κατάστημα. */
    private const REASON_STATUS = ['ΑΔ1' => 'locker', 'ΑΔ3' => 'transit', 'ΑΔ8' => 'delivered', 'ΔΠ1' => 'transit', 'ΠΑ1' => 'transit', 'ΠΑ2' => 'transit', 'ΠΑ4' => 'transit'];

    /**
     * Παρακολούθηση: ACS_Trackingsummary (σημαίες παράδοσης/επιστροφής) + ACS_TrackingDetails (κινήσεις).
     * Πριν από τη λίστα παραλαβής η ACS δεν γνωρίζει ακόμη το voucher: επιστρέφεται «created».
     */
    public function track(array $voucher): array
    {
        $no = (string) $voucher['number'];
        try {
            $sum = $this->call('ACS_Trackingsummary', ['Language' => 'GR', 'Voucher_No' => $no]);
        } catch (CarrierException $e) {
            if (preg_match('/not found|no acs shipment|δεν βρέθ/iu', $e->getMessage())) {
                return TrackUtil::result('created', 'Δεν έχει παραληφθεί ακόμη από την ACS.', null);
            }
            throw $e;
        }
        $row = TrackUtil::list($sum['ACSTableOutput']['Table_Data'] ?? [])[0] ?? null;
        if (!is_array($row)) {
            return TrackUtil::result('created', 'Δεν έχει παραληφθεί ακόμη από την ACS.', null);
        }
        $events = [];
        try {
            foreach (TrackUtil::list($this->call('ACS_TrackingDetails', ['Language' => 'GR', 'Voucher_No' => $no])['ACSTableOutput']['Table_Data'] ?? []) as $c) {
                if (is_array($c)) {
                    $notes = trim((string) ($c['checkpoint_notes'] ?? ''));
                    $events[] = ['at' => TrackUtil::time($c['checkpoint_date_time'] ?? null), 'text' => trim((string) ($c['checkpoint_action'] ?? '')) . ($notes !== '' ? ' — ' . $notes : ''),
                        'place' => (string) ($c['checkpoint_location'] ?? '')];
                }
            }
        } catch (CarrierException) {
            // οι κινήσεις είναι συμπληρωματικές· η κατάσταση βγαίνει από τη σύνοψη
        }
        $res = TrackUtil::result('unknown', '', null, $events);
        $latest = (string) ($res['events'][0]['text'] ?? '');
        // Οι κωδικοί έρχονται με ελληνικά γράμματα (ΑΠ1)· μερικές υλοποιήσεις τους δίνουν με λατινικά (AP1)
        $reason = strtr(mb_strtoupper(trim((string) ($row['non_delivery_reason_code'] ?? ''))), ['A' => 'Α', 'D' => 'Δ', 'P' => 'Π', 'S' => 'Σ', 'L' => 'Λ', 'E' => 'Ε']);
        $st = (int) ($row['shipment_status'] ?? 0);
        $status = match (true) {
            (int) ($row['returned_flag'] ?? 0) === 1 || $st === 7 => 'returned',
            (int) ($row['delivery_flag'] ?? 0) === 1 => 'delivered',
            $st === 6 => 'returning',
            $reason !== '' => self::REASON_STATUS[$reason] ?? 'failed',
            default => TrackUtil::guess($latest) ?? ($events || TrackUtil::time($row['pickup_date'] ?? null) ? 'transit' : 'created'),
        };
        $text = trim((string) ($row['delivery_info'] ?? '')) ?: $latest;
        $at = $res['at'] ?? ($status === 'delivered' ? TrackUtil::time($row['delivery_date'] ?? null) : null);
        return TrackUtil::result($status, $text, $at, $res['events'] ?? []);
    }

    public function test(): string
    {
        $out = $this->call('ACS_Area_Find_By_Zip_Code', ['Zip_Code' => '10431', 'Show_Only_Inaccessible_Areas' => 0, 'Language' => 'GR', 'Country' => 'GR']);
        $n = count($out['ACSTableOutput']['Table_Data'] ?? []);
        return "Η σύνδεση με την ACS λειτουργεί (δοκιμαστική αναζήτηση Τ.Κ.: {$n} περιοχές).";
    }

    /** Λίστα παραλαβής της ημέρας: οριστικοποιεί τα voucher. Επιστρέφει [αριθμός λίστας, PDF]. */
    public function pickupList(?string $date = null): array
    {
        $date ??= date('Y-m-d');
        $out = $this->call('ACS_Issue_Pickup_List', ['Language' => 'GR', 'Pickup_Date' => $date, 'MyData' => 0], 60);
        $no = trim((string) ($out['ACSValueOutput'][0]['PickupList_No'] ?? ''));
        if ($no === '') {
            $unprinted = array_filter(array_column($out['ACSTableOutput']['Table_Data'] ?? [], 'Unprinted_Vouchers'));
            throw new CarrierException('ACS: δεν εκδόθηκε λίστα παραλαβής' . ($unprinted ? ' — ατύπωτα voucher: ' . implode(', ', $unprinted) : '.'));
        }
        $pdf = self::findPdfs($this->call('ACS_Print_Pickup_List', ['Language' => 'GR', 'Mass_Number' => $no, 'Pickup_Date' => $date], 60))[0] ?? null;
        return [$no, $pdf];
    }

    /** PDF μέσα στην απάντηση: base64 κείμενο ή πίνακας bytes, σε οποιοδήποτε βάθος (ACSObjectOutput: voucher → pdf). */
    public static function findPdfs(mixed $v): array
    {
        if (is_string($v)) {
            if (str_starts_with($v, 'JVBER')) {
                $b = base64_decode($v, true);
                return $b !== false ? [$b] : [];
            }
            return str_starts_with($v, '%PDF') ? [$v] : [];
        }
        if (is_array($v)) {
            if ($v && array_is_list($v) && is_int($v[0]) && count($v) > 100 && $v[0] === 37 && ($v[1] ?? 0) === 80) {
                return [pack('C*', ...$v)];
            }
            $out = [];
            foreach ($v as $x) {
                array_push($out, ...self::findPdfs($x));
            }
            return $out;
        }
        return [];
    }

    /** «Τσιμισκή 18Α» → ["Τσιμισκή", "18Α"]. */
    public static function splitAddress(string $a): array
    {
        $a = trim(preg_replace('/\s+/u', ' ', $a));
        if (preg_match('/^(.*?\D)[\s,]+(\d+[\p{L}]?(?:[\-\/]\d+[\p{L}]?)?)\s*$/u', $a, $m)) {
            return [trim($m[1], " ,"), $m[2]];
        }
        return [$a, ''];
    }

    /** Ελληνικό κινητό (69…) πάει στο Recipient_Cell_Phone, σταθερό στο Recipient_Phone. */
    public static function phones(string $p): array
    {
        $d = preg_replace('/\D/', '', $p);
        $d = preg_replace('/^(0030|30)(?=\d{10}$)/', '', $d);
        if ($d === '') {
            return [null, null];
        }
        return str_starts_with($d, '69') ? [null, $d] : [$d, null];
    }

    /** Σήμερα· την Κυριακή η επόμενη Δευτέρα (η ACS δεν δέχεται Κυριακή ή αργία). */
    public static function pickupDate(): string
    {
        return date('N') === '7' ? date('Y-m-d', strtotime('+1 day')) : date('Y-m-d');
    }
}
