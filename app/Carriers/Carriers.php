<?php
declare(strict_types=1);

namespace App\Carriers;

use App\Core\App;
use App\Core\Crypto;
use App\Core\Settings;

/**
 * Μεταφορείς: ποιος κωδικός τρόπου αποστολής του SoftOne (SHIPMENT) πάει σε ποιον μεταφορέα,
 * σε ποια λειτουργία (test / live / χειροκίνητο voucher) και με ποια στοιχεία σύνδεσης.
 */
final class Carriers
{
    private const ENV = ['' => 'Production', 'test' => 'Test / δοκιμαστικό'];

    /** code => [όνομα, χρώμα, πεδία σύνδεσης [κλειδί, ετικέτα, μυστικό, επιλογές;], μορφή voucher test] */
    public const CATALOG = [
        'ACS'    => ['ACS Courier', '#d71920', [['api_key', 'ACS API key', true], ['company_id', 'Company ID', false], ['company_password', 'Company password', true], ['user_id', 'User ID', false], ['user_password', 'User password', true], ['billing_code', 'Κωδικός χρέωσης (Billing code)', false], ['print_type', 'Εκτυπωτής', false, ['1' => 'Θερμικός (ετικέτα)', '2' => 'Laser A4']]], '70########'],
        'BOXNOW' => ['BOX NOW', '#36b37e', [['api_url', 'Διεύθυνση API (κενό = production)', false], ['client_id', 'Client ID', false], ['client_secret', 'Client secret', true], ['partner_id', 'Partner ID (αν έχετε πολλούς)', false], ['origin', 'Σημείο παραλαβής (origin locationId)', false], ['compartment', 'Μέγεθος θυρίδας 1-3 (μόνο αν το origin είναι locker)', false]], '9#########'],
        'ELTA'   => ['ΕΛΤΑ Courier', '#004b8d', [['user_code', 'Κωδικός χρήστη (7 ψηφία)', false], ['user_pass', 'Κωδικός ασφαλείας', true], ['apost_code', 'Κωδικός πελάτη (π.χ. 010101 0005)', false], ['env', 'Περιβάλλον', false, self::ENV], ['paper', 'Ετικέτα', false, ['' => 'A6 (θερμικός)', 'A4' => 'A4']], ['api_url', 'Διεύθυνση API (κενό = προεπιλογή)', false]], 'ΕΛ#########GR'],
        'GENIKI' => ['Γενική Ταχυδρομική', '#0a7c3e', [['username', 'Username', false], ['password', 'Password', true], ['app_key', 'Application key', true], ['sub_code', 'Κέντρο κόστους (SubCode, προαιρετικό)', false], ['env', 'Περιβάλλον', false, self::ENV], ['format', 'Ετικέτα', false, ['Sticker' => 'Αυτοκόλλητο (θερμικός)', 'StickerF6' => 'Αυτοκόλλητο F6', 'Flyer' => 'A4']]], '##########'],
        'SPEEDEX'=> ['Speedex', '#f37021', [['username', 'Username', false], ['password', 'Password', true], ['customer_id', 'Κωδικός πελάτη (Customer ID)', false], ['agreement_id', 'Κωδικός σύμβασης (Agreement ID)', false], ['env', 'Περιβάλλον', false, self::ENV], ['paper', 'Ετικέτα', false, ['4' => 'A6', '2' => 'A5', '3' => '10 × 21 cm', '1' => 'A4']]], '7##########'],
        'COURIERCENTER' => ['Courier Center', '#e30613', [['username', 'Username (UserAlias)', false], ['password', 'Password', true], ['api_key', 'API key', true], ['account', 'Κωδικός λογαριασμού χρέωσης', false], ['template', 'Ετικέτα', false, ['singlepdf_100x150' => '100 × 150 (θερμικός)', 'singlepdf_100x170' => '100 × 170', 'singlepdf' => 'A4 — μία ανά σελίδα', 'pdf' => 'A4']], ['api_url', 'Διεύθυνση API (κενό = προεπιλογή)', false]], 'CC#########'],
        'TAXYDEMA' => ['Ταχυδέμα', '#00539f', [['username', 'Username (UserAlias)', false], ['password', 'Password', true], ['api_key', 'API key', true], ['account', 'Κωδικός πελάτη', false], ['template', 'Ετικέτα', false, ['singlepdf_100x150' => '100 × 150 (θερμικός)', 'singlepdf' => 'A4 — μία ανά σελίδα', 'pdf' => 'A4']], ['api_url', 'Διεύθυνση API (κενό = προεπιλογή)', false]], 'TX#########'],
        'SKROUTZ' => ['Skroutz Last Mile', '#f68b24', [['api_url', 'Διεύθυνση API (από τη Skroutz)', false], ['api_key', 'API key', true], ['pickup_location', 'Κωδικός σημείου παραλαβής', false], ['paper', 'Ετικέτα', false, ['' => 'Θερμικός', 'A4' => 'A4']]], 'SLM########'],
        'DHL'    => ['DHL Express', '#ffcc00', [['api_key', 'API key', false], ['api_secret', 'API secret', true], ['account', 'Αριθμός λογαριασμού', false], ['sender_zip', 'Τ.Κ. αποστολέα', false], ['sender_city', 'Πόλη αποστολέα', false], ['product', 'Κωδικός προϊόντος (κενό = N εσωτερικό / U ΕΕ)', false], ['box', 'Διαστάσεις κουτιού cm (π.χ. 30x20x10)', false], ['env', 'Περιβάλλον', false, self::ENV]], '##########'],
        'UPS'    => ['UPS', '#351c15', [['client_id', 'Client ID', false], ['client_secret', 'Client secret', true], ['account', 'Shipper number', false], ['sender_zip', 'Τ.Κ. αποστολέα', false], ['sender_city', 'Πόλη αποστολέα', false], ['service', 'Υπηρεσία', false, ['11' => 'UPS Standard', '65' => 'UPS Saver', '07' => 'UPS Express']], ['env', 'Περιβάλλον', false, self::ENV]], '1Z################'],
        'FEDEX'  => ['FedEx', '#4d148c', [['client_id', 'API key (Client ID)', false], ['client_secret', 'Secret key', true], ['account', 'Αριθμός λογαριασμού FedEx', false], ['sender_zip', 'Τ.Κ. αποστολέα', false], ['sender_city', 'Πόλη αποστολέα', false], ['service', 'Υπηρεσία', false, FedexCarrier::SERVICES], ['paper', 'Ετικέτα', false, ['' => '4 × 6 (θερμικός)', 'A4' => 'A4']], ['env', 'Περιβάλλον', false, self::ENV]], '############'],
        'STORE'  => ['Παραλαβή από κατάστημα', '#64748b', [], ''],
    ];

    /** Μεταφορείς με σύνδεση live API. */
    public const LIVE = ['ACS', 'BOXNOW', 'ELTA', 'GENIKI', 'SPEEDEX', 'COURIERCENTER', 'TAXYDEMA', 'SKROUTZ', 'DHL', 'UPS', 'FEDEX'];

    /** Μεταφορείς χωρίς ακύρωση μέσω API: το voucher ακυρώνεται μόνο εδώ και εμφανίζεται αυτή η σημείωση. */
    public const CANCEL_NOTES = [
        'ELTA' => 'Το voucher ακυρώθηκε εδώ. Η ΕΛΤΑ Courier δεν έχει ακύρωση μέσω API: ενημερώστε το κατάστημα να μην το παραλάβει.',
        'DHL'  => 'Το voucher ακυρώθηκε εδώ. Η DHL δεν χρεώνει αποστολή που δεν παραδόθηκε· αν είχε κλειστεί παραλαβή, ακυρώθηκε.',
    ];

    /** Μεταφορείς με κλείσιμο ημέρας (λίστα παραλαβής). */
    public const CLOSE_DAY = ['ACS', 'GENIKI'];
    public const MODES = ['off' => 'Ανενεργός', 'simple' => 'Απλός · χωρίς voucher', 'manual' => 'Απλός · χειροκίνητο voucher', 'test' => 'API · test (δοκιμαστικά voucher)', 'live' => 'API · live'];
    /** Ομάδες λειτουργιών για την οθόνη ρυθμίσεων. */
    public const MODE_GROUPS = ['Απλός μεταφορέας (χωρίς API)' => ['simple', 'manual'], 'Με σύνδεση API' => ['test', 'live']];
    /** Λειτουργίες χωρίς έκδοση voucher από την εφαρμογή. */
    public const NO_VOUCHER = ['off', 'simple'];

    /**
     * Όλοι οι μεταφορείς: ενσωματωμένοι + δικοί σας (χωρίς API), με το όνομα / χρώμα που ορίσατε.
     * @return array<string, array{0:string,1:string,2:array,3:string,custom?:bool}>
     */
    public static function all(): array
    {
        $saved = Settings::get('carriers') ?: [];
        $out = self::CATALOG;
        foreach ($saved as $code => $c) {
            if (!empty($c['custom']) && !isset($out[$code])) {
                $out[$code] = [(string) ($c['name'] ?? $code), (string) ($c['color'] ?? '#64748b'), [], '', 'custom' => true];
            }
        }
        foreach ($out as $code => &$c) {
            $c[0] = trim((string) ($saved[$code]['name'] ?? '')) ?: $c[0];
            $c[1] = preg_match('/^#[0-9a-f]{6}$/i', (string) ($saved[$code]['color'] ?? '')) ? $saved[$code]['color'] : $c[1];
        }
        unset($c);
        return $out;
    }

    public static function isCustom(string $code): bool
    {
        return !isset(self::CATALOG[$code]);
    }

    public static function config(): array
    {
        $saved = Settings::get('carriers') ?: [];
        $out = [];
        foreach (self::all() as $code => $c) {
            $out[$code] = array_merge(['mode' => in_array($code, ['ACS', 'BOXNOW', 'STORE'], true) ? 'test' : 'off', 'erp_codes' => self::defaultCodes($code), 'creds' => [], 'name' => '', 'color' => ''], (array) ($saved[$code] ?? []));
            // Δικοί σας μεταφορείς δεν έχουν API
            if (self::isCustom($code) && in_array($out[$code]['mode'], ['test', 'live'], true)) {
                $out[$code]['mode'] = 'manual';
            }
            // Παραλαβή από κατάστημα: πάντα χωρίς voucher (παλιές ρυθμίσεις «test»)
            if ($code === 'STORE' && in_array($out[$code]['mode'], ['test', 'live', 'manual'], true)) {
                $out[$code]['mode'] = 'simple';
            }
        }
        return $out;
    }

    /** Νέος κωδικός για δικό σας μεταφορέα από το όνομα. */
    public static function newCode(string $name, array $taken): string
    {
        $gr = ['Α' => 'A', 'Ά' => 'A', 'Β' => 'B', 'Γ' => 'G', 'Δ' => 'D', 'Ε' => 'E', 'Έ' => 'E', 'Ζ' => 'Z', 'Η' => 'I', 'Ή' => 'I', 'Θ' => 'TH', 'Ι' => 'I', 'Ί' => 'I', 'Ϊ' => 'I',
            'Κ' => 'K', 'Λ' => 'L', 'Μ' => 'M', 'Ν' => 'N', 'Ξ' => 'X', 'Ο' => 'O', 'Ό' => 'O', 'Π' => 'P', 'Ρ' => 'R', 'Σ' => 'S', 'Τ' => 'T', 'Υ' => 'Y', 'Ύ' => 'Y', 'Ϋ' => 'Y',
            'Φ' => 'F', 'Χ' => 'CH', 'Ψ' => 'PS', 'Ω' => 'O', 'Ώ' => 'O'];
        $base = 'C_' . (substr((string) preg_replace('/[^A-Z0-9]/', '', strtr(mb_strtoupper($name), $gr)), 0, 12) ?: 'CARRIER');
        $code = $base;
        for ($i = 2; isset($taken[$code]); $i++) {
            $code = $base . $i;
        }
        return $code;
    }

    private static function defaultCodes(string $code): string
    {
        return ['ACS' => '101', 'BOXNOW' => '102', 'ELTA' => '103', 'STORE' => '104'][$code] ?? '';
    }

    public static function save(array $cfg): void
    {
        Settings::set('carriers', $cfg);
    }

    /** Μεταφορέας για μια παραγγελία, από τον κωδικό τρόπου αποστολής του SoftOne. */
    public static function forOrder(array $o): ?string
    {
        $cfg = self::config();
        // Αλλαγή μεταφορέα από την Εκτέλεση (ή ο μεταφορέας του τελευταίου voucher)
        if (!empty($o['carrier']) && isset($cfg[$o['carrier']]) && $cfg[$o['carrier']]['mode'] !== 'off') {
            return (string) $o['carrier'];
        }
        foreach ($cfg as $code => $c) {
            if ($c['mode'] === 'off') {
                continue;
            }
            $codes = array_map('mb_strtoupper', array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $c['erp_codes']))));
            $ship = (string) ($o['shipment_id'] ?? '');
            // Πρώτα ο τρόπος αποστολής (ShipmentId, π.χ. 102 ή S:102), μετά ο μεταφορέας (CarrierId)
            if ($ship !== '' && (in_array($ship, $codes, true) || in_array('S:' . $ship, $codes, true))) {
                return $code;
            }
        }
        foreach ($cfg as $code => $c) {
            if ($c['mode'] === 'off') {
                continue;
            }
            $codes = array_map('mb_strtoupper', array_filter(array_map('trim', preg_split('/[,;\s]+/', (string) $c['erp_codes']))));
            if (in_array(mb_strtoupper((string) $o['courier_code']), $codes, true)) {
                return $code;
            }
        }
        // Χωρίς μεταφορέα στο SoftOne: ο τρόπος αποστολής «παραλαβή από κατάστημα» πάει στο STORE
        if (str_starts_with((string) ($o['courier_code'] ?? ''), 'S:') && ($cfg['STORE']['mode'] ?? 'off') !== 'off'
            && preg_match('/κατάστημα|καταστημα|store|shop|παραλαβ|pick\s*-?\s*up/iu', (string) ($o['courier_name'] ?? '') . ' ' . (string) $o['courier_code'])) {
            return 'STORE';
        }
        // Τελευταία επιλογή: από το όνομα του μεταφορέα του SoftOne (π.χ. «BOX NOW Α Ε» χωρίς τρόπο αποστολής),
        // μόνο για ενεργούς μεταφορείς
        $name = mb_strtoupper((string) ($o['courier_name'] ?? ''));
        if ($name !== '') {
            foreach (self::NAME_HINTS as $code => $re) {
                if (($cfg[$code]['mode'] ?? 'off') !== 'off' && preg_match($re, $name)) {
                    return $code;
                }
            }
        }
        return null;
    }

    /** Αναγνώριση μεταφορέα από το όνομα του SoftOne (όταν δεν ταιριάζει κανένας κωδικός). */
    private const NAME_HINTS = [
        'BOXNOW' => '/BOX\s*NOW/u',
        'ACS' => '/\bACS\b/u',
        'ELTA' => '/ΕΛΤΑ|ELTA/u',
        'GENIKI' => '/ΓΕΝΙΚΗ\s*ΤΑΧ|GENIKI|TAXYDROMIKI/u',
        'SPEEDEX' => '/SPEEDEX/u',
        'COURIERCENTER' => '/COURIER\s*CENTER/u',
        'TAXYDEMA' => '/ΤΑΧΥΔΕΜΑ|TAXYDEMA/u',
        'SKROUTZ' => '/SKROUTZ/u',
        'DHL' => '/\bDHL\b/u',
        'UPS' => '/\bUPS\b/u',
        'FEDEX' => '/FED\s*EX|\bTNT\b/u',
    ];

    /** Ενεργοί μεταφορείς για επιλογή στην Εκτέλεση. @return list<array{code:string,name:string,color:string,mode:string}> */
    public static function enabled(): array
    {
        $out = [];
        foreach (self::config() as $code => $c) {
            if ($c['mode'] !== 'off') {
                $out[] = ['code' => $code, 'name' => self::name($code), 'color' => self::color($code), 'mode' => $c['mode']];
            }
        }
        return $out;
    }

    public static function name(?string $code): string
    {
        return self::all()[(string) $code][0] ?? (string) $code;
    }

    public static function color(?string $code): string
    {
        return self::all()[(string) $code][1] ?? '#94a3b8';
    }

    /** Η λειτουργία εκδίδει voucher (χειροκίνητο, test ή live). */
    public static function issuesVoucher(?string $code): bool
    {
        return $code !== null && $code !== 'STORE' && !in_array(self::config()[$code]['mode'] ?? 'off', self::NO_VOUCHER, true);
    }

    public static function make(string $code): Carrier
    {
        $c = self::config()[$code] ?? throw new \RuntimeException("Άγνωστος μεταφορέας $code");
        return match ($c['mode']) {
            'test'   => new TestCarrier($code, self::CATALOG[$code][3] ?? '##########'),
            'live'   => self::live($code),
            default  => throw new \RuntimeException(self::name($code) . ': ο μεταφορέας δεν εκδίδει voucher αυτόματα.'),
        };
    }

    /** Το live adapter, ανεξάρτητα από την τρέχουσα λειτουργία (π.χ. ακύρωση/επανεκτύπωση live voucher). */
    public static function live(string $code): Carrier
    {
        return match ($code) {
            'ACS'    => new AcsCarrier(self::credentials($code)),
            'BOXNOW' => new BoxNowCarrier(self::credentials($code)),
            'ELTA'   => new EltaCarrier(self::credentials($code)),
            'GENIKI' => new GenikiCarrier(self::credentials($code)),
            'SPEEDEX' => new SpeedexCarrier(self::credentials($code)),
            'COURIERCENTER', 'TAXYDEMA' => new QualcoCarrier($code, self::credentials($code)),
            'SKROUTZ' => new SkroutzCarrier(self::credentials($code)),
            'DHL'    => new DhlCarrier(self::credentials($code)),
            'UPS'    => new UpsCarrier(self::credentials($code)),
            'FEDEX'  => new FedexCarrier(self::credentials($code)),
            default  => throw new CarrierException(self::name($code) . ': η σύνδεση live δεν είναι ακόμη διαθέσιμη. Χρησιμοποιήστε test ή χειροκίνητο voucher.'),
        };
    }

    /** Στοιχεία σύνδεσης με αποκρυπτογραφημένα μυστικά (για τα live adapters). */
    public static function credentials(string $code): array
    {
        $c = self::config()[$code]['creds'] ?? [];
        foreach (self::CATALOG[$code][2] ?? [] as [$k, , $secret]) {
            if ($secret && isset($c[$k])) {
                $c[$k] = Crypto::decrypt($c[$k]) ?? '';
            }
        }
        return $c;
    }

    /** PDF ετικετών του μεταφορέα για ένα voucher, με cache στο storage/labels. */
    public static function labelPdfs(array $v): array
    {
        $dir = \App\Core\Tenant::dir() . '/labels';
        $base = $dir . '/' . preg_replace('/[^\w\-]/', '_', $v['carrier'] . '_' . $v['number']);
        $files = glob($base . '_*.pdf') ?: [];
        if ($files) {
            sort($files);
            return array_map('file_get_contents', $files);
        }
        $pdfs = self::live($v['carrier'])->labels([$v]);
        is_dir($dir) || mkdir($dir, 0775, true);
        foreach ($pdfs as $i => $pdf) {
            file_put_contents($base . '_' . $i . '.pdf', $pdf);
        }
        return $pdfs;
    }

    public static function trackingUrl(string $carrier, string $number): ?string
    {
        return match ($carrier) {
            'ACS'     => 'https://www.acscourier.net/el/myacs/anafores-apostolwn/anazitisi-apostolwn/?trackingNumber=' . rawurlencode($number),
            'BOXNOW'  => 'https://boxnow.gr/el/?track=' . rawurlencode($number),
            'ELTA'    => 'https://itemsearch.elta.gr/el-GR/Query/Direct/' . rawurlencode($number),
            'GENIKI'  => 'https://www.taxydromiki.com/track/' . rawurlencode($number),
            'SPEEDEX' => 'https://www.speedex.gr/speedex/NewTrackAndTrace.aspx?number=' . rawurlencode($number),
            'DHL'     => 'https://www.dhl.com/gr-el/home/tracking.html?tracking-id=' . rawurlencode($number),
            'UPS'     => 'https://www.ups.com/track?loc=el_GR&tracknum=' . rawurlencode($number),
            'FEDEX'   => 'https://www.fedex.com/fedextrack/?trknbr=' . rawurlencode($number),
            default   => null,
        };
    }
}
