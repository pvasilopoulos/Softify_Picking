<?php
declare(strict_types=1);

namespace App\Carriers;

/** Δοκιμαστικά voucher στη μορφή του μεταφορέα (# = ψηφίο). Δεν γίνεται καμία κλήση στον μεταφορέα. */
final class TestCarrier implements Carrier, Tracks
{
    public function __construct(private readonly string $code, private readonly string $pattern)
    {
    }

    public function create(array $shipment): array
    {
        $gen = function (): string {
            $p = $this->pattern ?: 'T#########';
            return preg_replace_callback('/#/', static fn() => (string) random_int(0, 9), $p);
        };
        $main = $gen();
        $parcels = [$main];
        for ($i = 2; $i <= max(1, (int) $shipment['parcels']); $i++) {
            $parcels[] = $gen();
        }
        return ['number' => $main, 'parcels' => $parcels, 'test' => true];
    }

    public function cancel(array $voucher): void
    {
    }

    public function labels(array $vouchers): array
    {
        throw new CarrierException('Τα δοκιμαστικά voucher τυπώνονται με την ετικέτα της εφαρμογής.');
    }

    public function test(): string
    {
        return 'Λειτουργία test: δεν γίνεται σύνδεση με τον μεταφορέα.';
    }
    /**
     * Προσομοίωση παρακολούθησης για δοκιμαστικά voucher, σταθερή για κάθε αριθμό:
     * καταχώριση → σε μεταφορά (2 ώρες) → σε διανομή (επόμενη εργάσιμη 08:00) → παραδόθηκε (14:00).
     * Περίπου 1 στα 10 έχει ανεπιτυχή παράδοση και 1 στα 20 επιστρέφει, για να φαίνονται οι προβληματικές.
     */
    public function track(array $voucher, ?int $now = null): array
    {
        $now ??= time();
        $c = strtotime((string) ($voucher['created_at'] ?? 'now')) ?: $now;
        $h = abs(crc32((string) $voucher['number'])) % 100;
        $day = strtotime(date('Y-m-d', $c) . ' +1 day');
        while ((int) date('N', $day) >= 6) {
            $day += 86400;
        }
        $ev = [[date('Y-m-d H:i:s', $c), 'Καταχώριση αποστολής', 'Αποστολέας']];
        $step = static function (int $t, string $txt, string $place) use (&$ev, $now): bool {
            if ($t > $now) {
                return false;
            }
            $ev[] = [date('Y-m-d H:i:s', $t), $txt, $place];
            return true;
        };
        $status = 'created';
        if ($step($c + 7200, 'Παραλαβή από τον μεταφορέα', 'Κέντρο διαλογής')) {
            $status = 'transit';
            if ($step($day + 8 * 3600, 'Σε διανομή', 'Κατάστημα παράδοσης')) {
                $status = 'out';
                if ($h < 10 && $step($day + 13 * 3600, 'Ανεπιτυχής επίδοση: απών παραλήπτης', 'Κατάστημα παράδοσης')) {
                    $status = 'failed';
                } elseif ($h >= 10 && $h < 15 && $step($day + 13 * 3600, 'Άρνηση παραλαβής — επιστροφή στον αποστολέα', 'Κατάστημα παράδοσης')) {
                    $status = 'returning';
                } elseif ($h >= 15 && $step($day + 14 * 3600, 'Παραδόθηκε', 'Παραλήπτης')) {
                    $status = 'delivered';
                }
            }
        }
        $events = array_map(static fn($e) => ['at' => $e[0], 'text' => $e[1] . ' (δοκιμαστικό)', 'place' => $e[2]], array_reverse($ev));
        return ['status' => $status, 'text' => $events[0]['text'], 'at' => $events[0]['at'], 'events' => $events];
    }
}
