<?php
declare(strict_types=1);

namespace App\Carriers;

/**
 * ΕΛΤΑ Courier — web services CREATEAWB / PELB64VG / PELTT01 (SOAP, POST στη ρίζα, namespace «/ΥΠΗΡΕΣΙΑ», μέθοδος READ).
 * Όλα τα πεδία είναι πεζά και στέλνονται όλα, με τη σειρά του WSDL. st_flag 0 = OK.
 * Δεν υπάρχει υπηρεσία ακύρωσης: η ακύρωση γίνεται από το κατάστημα ΕΛΤΑ Courier.
 */
final class EltaCarrier implements Carrier, Tracks
{
    public const PROD = 'https://wsprod.elta-courier.gr';
    public const TEST = 'https://wsstage.elta-courier.gr';

    private const FLAGS = [1 => 'λάθος ταχυδρομικός κώδικας', 2 => 'λάθος κωδικός χρήστη', 3 => 'λάθος κωδικός ασφαλείας', 5 => 'λείπει βάρος ή τεμάχια', 6 => 'λάθος κωδικός πελάτη', 7 => 'λάθος ή κενό τηλέφωνο'];

    private string $url;
    private string $apost;
    private string $sub;

    public function __construct(private readonly array $c)
    {
        foreach (['user_code' => 'Κωδικός χρήστη (7 ψηφία)', 'user_pass' => 'Κωδικός ασφαλείας', 'apost_code' => 'Κωδικός πελάτη'] as $k => $l) {
            if (trim((string) ($c[$k] ?? '')) === '') {
                throw new CarrierException("ΕΛΤΑ Courier: λείπει το στοιχείο «{$l}» στις Ρυθμίσεις → Μεταφορείς.");
            }
        }
        $this->url = rtrim(trim((string) ($c['api_url'] ?? '')) ?: (($c['env'] ?? '') === 'test' ? self::TEST : self::PROD), '/');
        // «010101 0005» ή «0101010005» → κωδικός 010101 + υποκωδικός 0005
        $code = preg_replace('/\s+/', '', (string) $c['apost_code']);
        [$this->apost, $this->sub] = [substr($code, 0, 6), (string) substr($code, 6)];
        if (trim((string) ($c['apost_sub_code'] ?? '')) !== '') {
            $this->sub = trim((string) $c['apost_sub_code']);
        }
    }

    private function read(string $service, array $fields, int $timeout = 45): \SimpleXMLElement
    {
        $r = Http::soap($this->url, '', 'READ', '/' . $service, $fields, $timeout);
        $x = $r['xml'];
        if (!$x || !isset($x->st_flag)) {
            throw new CarrierException("ΕΛΤΑ Courier: μη αναμενόμενη απάντηση από {$service} (HTTP {$r['status']}).");
        }
        return $x;
    }

    private static function err(\SimpleXMLElement $x): string
    {
        $f = (int) $x->st_flag;
        $t = trim((string) $x->st_title);
        return "st_flag {$f}" . ($t !== '' ? ' — ' . $t : (isset(self::FLAGS[$f]) ? ' — ' . self::FLAGS[$f] : ''));
    }

    private static function phone10(string $p): string
    {
        $d = preg_replace('/\D/', '', $p);
        return substr((string) preg_replace('/^(0030|30)(?=\d{10}$)/', '', $d), 0, 10);
    }

    public function create(array $s): array
    {
        $cod = round((float) $s['cod'], 2);
        $n = max(1, min(150, (int) $s['parcels']));
        $tel = self::phone10((string) $s['phone']);
        $mobile = str_starts_with($tel, '69');
        $fields = [
            'pel_user_code' => trim((string) $this->c['user_code']), 'pel_user_pass' => (string) $this->c['user_pass'],
            'pel_apost_code' => $this->apost, 'pel_apost_sub_code' => $this->sub, 'pel_user_lang' => '',
            'pel_paral_name' => mb_substr((string) $s['name'], 0, 150), 'pel_paral_address' => mb_substr((string) $s['address'], 0, 150),
            'pel_paral_area' => mb_substr((string) $s['city'], 0, 40), 'pel_paral_tk' => substr(preg_replace('/\D/', '', (string) $s['zip']), 0, 5),
            'pel_paral_thl_1' => $mobile ? '' : $tel, 'pel_paral_thl_2' => $mobile ? $tel : '',
            'pel_service' => trim((string) $s['locker']) !== '' ? '2' : '1',
            'pel_baros' => number_format(max(0.5, (float) ($s['weight'] ?: 0.5)), 3, '.', ''), 'pel_temaxia' => str_pad((string) $n, 3, '0', STR_PAD_LEFT),
            'pel_paral_sxolia' => mb_substr((string) ($s['comments'] ?? ''), 0, 100), 'pel_sur_1' => '0', 'pel_sur_2' => '0', 'pel_sur_3' => '0',
            'pel_ant_poso' => $cod > 0 ? number_format($cod, 2, '.', '') : '', 'pel_ant_poso1' => '', 'pel_ant_poso2' => '', 'pel_ant_poso3' => '', 'pel_ant_poso4' => '',
            'pel_ant_date1' => '', 'pel_ant_date2' => '', 'pel_ant_date3' => '', 'pel_ant_date4' => '', 'pel_asf_poso' => '',
            'pel_ref_no' => mb_substr(preg_replace('/[^\p{L}\p{N}]/u', '', (string) $s['ref']), 0, 30),
        ];
        $x = $this->read('CREATEAWB', $fields, 60);
        $main = trim((string) $x->vg_code);
        if ((int) $x->st_flag !== 0 || $main === '') {
            throw new CarrierException('ΕΛΤΑ Courier: η αποστολή δεν δημιουργήθηκε (' . self::err($x) . ').');
        }
        $all = [$main];
        foreach ($x->vg_child ?? [] as $ch) {
            if (($v = trim((string) $ch)) !== '') {
                $all[] = $v;
            }
        }
        return ['number' => $main, 'parcels' => array_values(array_unique($all)), 'test' => false];
    }

    public function cancel(array $voucher): void
    {
        // Χωρίς ακύρωση στο web service: ακυρώνεται μόνο εδώ· η ΕΛΤΑ ενημερώνεται από το κατάστημα (Carriers::CANCEL_NOTES)
    }

    public function labels(array $vouchers): array
    {
        $pdfs = [];
        foreach (array_column($vouchers, 'number') as $vg) {
            $x = $this->read('PELB64VG', ['pel_user_code' => trim((string) $this->c['user_code']), 'pel_user_pass' => (string) $this->c['user_pass'],
                'pel_apost_code' => $this->apost, 'vg_code' => (string) $vg, 'paper_size' => ($this->c['paper'] ?? '') === 'A4' ? '0' : '1'], 60);
            $b = base64_decode((string) $x->b64_string, true);
            if ((int) $x->st_flag !== 0 || $b === false || !str_starts_with($b, '%PDF')) {
                throw new CarrierException("ΕΛΤΑ Courier: δεν επιστράφηκε PDF για το {$vg} (" . self::err($x) . ').');
            }
            $pdfs[] = $b;
        }
        return $pdfs;
    }

    /**
     * Παρακολούθηση: υπηρεσία PELTT01 (READ). web_status: κινήσεις (νεότερη πρώτη) με web_date YYYYMMDD / web_time HHMM·
     * pod_date / pod_name συμπληρώνονται μόνο όταν παραδοθεί. Η ΕΛΤΑ δεν δίνει κωδικούς κατάστασης, μόνο κείμενο.
     */
    public function track(array $voucher): array
    {
        $vg = (string) $voucher['number'];
        $x = $this->read('PELTT01', ['wpel_code' => $this->apost, 'wpel_user' => trim((string) $this->c['user_code']), 'wpel_pass' => (string) $this->c['user_pass'],
            'wpel_vg' => $vg, 'wpel_ref' => '', 'wpel_flag' => '1']);
        if ((int) $x->st_flag !== 0) {
            throw new CarrierException("ΕΛΤΑ Courier: η παρακολούθηση του {$vg} απέτυχε (" . self::err($x) . ').');
        }
        $events = [];
        foreach ($x->web_status ?? [] as $w) {
            $events[] = ['at' => TrackUtil::time(trim((string) $w->web_date) . ' ' . trim((string) $w->web_time)), 'text' => trim((string) $w->web_status_title), 'place' => trim((string) $w->web_station)];
        }
        $res = TrackUtil::result('unknown', '', null, $events);
        $latest = (string) ($res['events'][0]['text'] ?? '');
        $pod = TrackUtil::time(trim((string) $x->pod_date) . ' ' . trim((string) $x->pod_time));
        if (trim((string) $x->pod_date) !== '' && !preg_match('/^0+$/', trim((string) $x->pod_date))) {
            // Παράδοση· αν όμως η τελευταία κίνηση είναι επιστροφή, η «παράδοση» έγινε στον αποστολέα
            $g = TrackUtil::guess($latest);
            $status = in_array($g, ['returned', 'returning'], true) ? 'returned' : 'delivered';
            $name = trim((string) $x->pod_name);
            return TrackUtil::result($status, $latest ?: ('Παραδόθηκε' . ($name !== '' ? " σε {$name}" : '')), $pod ?? $res['at'], $res['events'] ?? []);
        }
        $status = TrackUtil::guess($latest) ?? ($events ? 'transit' : 'created');
        return TrackUtil::result($status, $latest ?: 'Δεν υπάρχουν κινήσεις ακόμη.', $res['at'], $res['events'] ?? []);
    }

    public function test(): string
    {
        // Ετικέτα ανύπαρκτου voucher: με σωστά στοιχεία το σφάλμα αφορά το voucher, όχι τον χρήστη
        $x = $this->read('PELB64VG', ['pel_user_code' => trim((string) $this->c['user_code']), 'pel_user_pass' => (string) $this->c['user_pass'],
            'pel_apost_code' => $this->apost, 'vg_code' => 'XX000000000GR', 'paper_size' => '1']);
        $f = (int) $x->st_flag;
        if (in_array($f, [2, 3, 6], true) || preg_match('/χρήστη|ασφαλ|πελάτη|κωδικ/iu', (string) $x->st_title)) {
            throw new CarrierException('ΕΛΤΑ Courier: τα στοιχεία δεν έγιναν δεκτά (' . self::err($x) . ').');
        }
        return 'Η σύνδεση με την ΕΛΤΑ Courier λειτουργεί (η δοκιμή απάντησε: ' . self::err($x) . ').';
    }
}
