<?php
declare(strict_types=1);

namespace App\Carriers;

/**
 * Κοινά εργαλεία για το track() των μεταφορέων: ώρες σε Europe/Athens, ταξινόμηση γεγονότων
 * και αναγνώριση κατάστασης από ελεύθερο κείμενο (ελληνικά / αγγλικά), όταν ο μεταφορέας δεν δίνει κωδικούς.
 */
final class TrackUtil
{
    public const TZ = 'Europe/Athens';
    public const MAX_EVENTS = 20;

    /**
     * Ώρα σε 'Y-m-d H:i:s' (Europe/Athens). Χωρίς ζώνη στο κείμενο: θεωρείται ήδη ώρα Ελλάδας, εκτός αν δοθεί $tz.
     * Δέχεται ISO-8601 (με/χωρίς κλάσματα και ζώνη), «YYYYMMDD» + «HHMM[SS]», «dd/mm/yyyy hh:mm».
     */
    public static function time(mixed $v, ?string $tz = null): ?string
    {
        $s = trim((string) ($v ?? ''));
        if ($s === '' || str_starts_with($s, '0001-01-01') || preg_match('/^0+$/', $s)) {
            return null;
        }
        if (preg_match('/^(\d{4})(\d{2})(\d{2})\s*(\d{2})?:?(\d{2})?:?(\d{2})?$/', $s, $m)) {
            $s = "{$m[1]}-{$m[2]}-{$m[3]} " . ($m[4] ?? '00') . ':' . (($m[5] ?? '') !== '' ? $m[5] : '00') . ':' . (($m[6] ?? '') !== '' ? $m[6] : '00');
        } elseif (preg_match('#^(\d{1,2})[/.\-](\d{1,2})[/.\-](\d{4})(?:\s+(\d{1,2}):(\d{2})(?::(\d{2}))?)?$#', $s, $m)) {
            $s = sprintf('%04d-%02d-%02d %02d:%02d:%02d', $m[3], $m[2], $m[1], $m[4] ?? 0, $m[5] ?? 0, $m[6] ?? 0);
        }
        // κλάσματα δευτερολέπτου με 1–7 ψηφία (.NET): κρατάμε μόνο τα δευτερόλεπτα
        $s = (string) preg_replace('/(\d{2}:\d{2}:\d{2})\.\d+/', '$1', $s);
        try {
            $d = new \DateTimeImmutable($s, new \DateTimeZone($tz ?? self::TZ));
        } catch (\Exception) {
            return null;
        }
        if ((int) $d->format('Y') < 2000) {
            return null;
        }
        return $d->setTimezone(new \DateTimeZone(self::TZ))->format('Y-m-d H:i:s');
    }

    /**
     * Τελικό αποτέλεσμα: γεγονότα νεότερα πρώτα (μέχρι MAX_EVENTS), χωρίς κενά κείμενα.
     * @param list<array{at:?string, text:string, place?:string}> $events
     */
    public static function result(string $status, string $text, ?string $at, array $events = []): array
    {
        $events = array_values(array_filter(array_map(static function (array $e): array {
            $e['text'] = trim((string) ($e['text'] ?? ''));
            if (isset($e['place'])) {
                $e['place'] = trim((string) $e['place']);
                if ($e['place'] === '') {
                    unset($e['place']);
                }
            }
            return $e;
        }, $events), static fn(array $e) => $e['text'] !== ''));
        // σταθερή ταξινόμηση: νεότερο πρώτο, όσα δεν έχουν ώρα στο τέλος
        $idx = array_keys($events);
        usort($idx, static fn(int $a, int $b) => [($events[$b]['at'] ?? '') , $a] <=> [($events[$a]['at'] ?? ''), $b]);
        $events = array_map(static fn(int $i) => $events[$i], array_slice($idx, 0, self::MAX_EVENTS));
        $out = ['status' => $status, 'text' => trim($text), 'at' => $at ?? ($events[0]['at'] ?? null)];
        if ($out['text'] === '' && $events) {
            $out['text'] = $events[0]['text'];
        }
        if ($events) {
            $out['events'] = $events;
        }
        return $out;
    }

    /** Κεφαλαία χωρίς τόνους, για σύγκριση κειμένων. */
    public static function norm(string $s): string
    {
        $s = mb_strtoupper($s, 'UTF-8');
        return strtr($s, ['Ά' => 'Α', 'Έ' => 'Ε', 'Ή' => 'Η', 'Ί' => 'Ι', 'Ϊ' => 'Ι', 'Ό' => 'Ο', 'Ύ' => 'Υ', 'Ϋ' => 'Υ', 'Ώ' => 'Ω']);
    }

    /**
     * Κατάσταση από ελεύθερο κείμενο του μεταφορέα· null αν δεν αναγνωρίζεται.
     * Η σειρά μετρά: πρώτα ακύρωση/επιστροφή/αποτυχία, ώστε π.χ. «ΑΠΟΤΥΧΙΑ ΠΑΡΑΔΟΣΗΣ» να μη διαβαστεί ως παράδοση.
     */
    public static function guess(string $text): ?string
    {
        $t = self::norm($text);
        if (trim($t) === '') {
            return null;
        }
        $rules = [
            'cancelled' => ['ΑΚΥΡΩ', 'CANCEL'],
            'returned'  => ['ΕΠΙΣΤΡΑΦΗΚΕ', 'ΕΠΕΣΤΡΑΦΗ', 'ΠΑΡΑΔΟΘΗΚΕ ΣΤΟΝ ΑΠΟΣΤΟΛΕΑ', 'ΠΑΡΑΔΟΣΗ ΣΤΟΝ ΑΠΟΣΤΟΛΕΑ', 'RETURNED TO', 'RETURNED'],
            'returning' => ['ΕΠΙΣΤΡΟΦ', 'ΠΡΟΣ ΑΠΟΣΤΟΛΕΑ', 'RETURN'],
            'failed'    => ['ΑΠΟΤΥΧ', 'ΑΝΕΠΙΤΥΧ', 'ΑΔΥΝΑΜΙΑ', 'ΑΠΩΝ', 'ΑΠΟΥΣ', 'ΑΡΝΗΣ', 'ΑΡΝΗΘΗΚΕ', 'ΛΑΘΟΣ ΔΙΕΥΘ', 'ΕΛΛΙΠΗΣ ΔΙΕΥΘ', 'ΑΓΝΩΣΤ',
                'ΔΕΝ ΠΑΡΑΔ', 'ΜΗ ΠΑΡΑΔ', 'ΚΡΑΤΗΣΗ', 'ΑΠΩΛΕΙ', 'ΖΗΜΙΑ', 'FAILED', 'EXCEPTION', 'REFUS', 'UNSUCCESSFUL', 'NOT HOME', 'ATTEMPT', 'LOST', 'DAMAGE'],
            'out'       => ['ΠΡΟΣ ΠΑΡΑΔΟΣΗ', 'ΓΙΑ ΠΑΡΑΔΟΣΗ', 'ΣΕ ΔΙΑΝΟΜΗ', 'ΣΤΟΝ ΔΙΑΝΟΜΕΑ', 'ΣΕ ΔΙΑΝΟΜΕΑ', 'ΣΤΟ ΔΙΑΝΟΜΕΑ', 'ΧΡΕΩΣΗ ΣΕ ΔΙΑΝΟΜΕΑ', 'OUT FOR DELIVERY', 'WITH DELIVERY COURIER', 'ON VEHICLE FOR DELIVERY'],
            'delivered' => ['ΠΑΡΑΔΟΘΗΚΕ', 'ΠΑΡΑΔΟΜΕΝ', 'ΕΠΙΔΟΘΗΚΕ', 'ΠΑΡΑΔΟΣΗ ΣΤΟΝ ΠΑΡΑΛΗΠΤΗ', 'ΠΑΡΑΛΗΦΘΗΚΕ ΑΠΟ ΤΟΝ ΠΑΡΑΛΗΠΤΗ', 'DELIVERED'],
            'locker'    => ['LOCKER', 'SMART POINT', 'SMARTPOINT', 'ACCESS POINT', 'ΘΥΡΙΔ', 'ΑΝΑΜΟΝΗ ΠΑΡΑΛΑΒΗΣ', 'ΠΡΟΣ ΠΑΡΑΛΑΒΗ', 'ΓΙΑ ΠΑΡΑΛΑΒΗ ΑΠΟ', 'READY FOR PICKUP', 'AWAITING COLLECTION'],
            'created'   => ['ΕΚΤΥΠΩΣΗ ΕΤΙΚΕΤΑΣ', 'ΕΚΤΥΠΩΣΗ ΚΑΤΑΣΤΑΣΗΣ', 'ΑΝΑΜΟΝΗ ΑΝΑΘΕΣΗΣ', 'ΚΑΤΑΧΩΡ', 'ΔΗΜΙΟΥΡΓ', 'LABEL CREATED', 'SHIPMENT INFORMATION SENT', 'ORDER CREATED', 'INFORMATION RECEIVED'],
            'transit'   => ['ΠΑΡΑΛΑΒΗ', 'ΠΑΡΑΛΗΦΘΗΚΕ', 'ΜΕΤΑΦΟΡ', 'ΑΦΙΞΗ', 'ΑΝΑΧΩΡΗΣΗ', 'ΕΙΣΑΓΩΓΗ', 'ΕΞΑΓΩΓΗ', 'ΔΙΑΛΟΓ', 'ΚΕΝΤΡΟ', 'ΔΙΑΚΙΝΗΣ', 'ΠΡΟΩΘΗΣ',
                'TRANSIT', 'PICKED UP', 'ARRIVED', 'DEPARTED', 'PROCESSED', 'SORT', 'FACILITY'],
        ];
        foreach ($rules as $status => $words) {
            foreach ($words as $w) {
                if (str_contains($t, $w)) {
                    return $status;
                }
            }
        }
        // ACS: η κίνηση «ΠΑΡΑΔΟΣΗ» σκέτη σημαίνει παράδοση στον παραλήπτη
        return preg_match('/^\s*ΠΑΡΑΔΟΣΗ\s*$/u', $t) ? 'delivered' : null;
    }

    /** Λίστα από SimpleXML (ένα ή πολλά στοιχεία) ή από JSON (αντικείμενο ή λίστα). */
    public static function list(mixed $v): array
    {
        if ($v instanceof \SimpleXMLElement) {
            $out = [];
            foreach ($v as $x) {
                $out[] = $x;
            }
            return $out;
        }
        if (!is_array($v) || !$v) {
            return [];
        }
        return array_is_list($v) ? $v : [$v];
    }
}
