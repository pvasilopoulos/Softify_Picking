<?php
declare(strict_types=1);

namespace App\Carriers;

/** Δοκιμαστικά voucher στη μορφή του μεταφορέα (# = ψηφίο). Δεν γίνεται καμία κλήση στον μεταφορέα. */
final class TestCarrier implements Carrier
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
}
