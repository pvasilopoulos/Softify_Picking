<?php
declare(strict_types=1);

namespace App\Soft1;

/**
 * Μορφή της custom υπηρεσίας παραγγελιών του SoftOne: λίστα [{FINDOC, HEADER:{…}, DETAILS:[…]}].
 * Μετατρέπεται στις «επίπεδες» γραμμές που διαβάζει ο συγχρονισμός (μία ανά γραμμή παραγγελίας).
 *
 * - Διπλές παραγγελίες (ίδιο FINDOC) και διπλές γραμμές (ίδιο MTRLINES) αγνοούνται: προέρχονται από join στο SoftOne.
 * - Το απόθεμα (Qty1000· παλιότερα Ypol1000) είναι ανά παραλλαγή (MTRL + MtrDim1 χρώμα + MtrDim2 μέγεθος + MtrDim3), οπότε η κατανομή
 *   γίνεται ανά παραλλαγή με κλειδί sku(). Στο SoftOne στέλνεται πάντα το πραγματικό MTRL και η γραμμή-πηγή (MTRLINES).
 * - Αντικαταβολή: όταν ο τρόπος πληρωμής είναι αντικαταβολή, εισπράττεται το TotalAmount (περιλαμβάνει τα έξοδα).
 */
final class OrderFormat
{
    private const SIZE_ORDER = ['XXSMALL' => 1, 'XXS' => 1, 'XSMALL' => 2, 'XS' => 2, 'SMALL' => 3, 'S' => 3, 'MEDIUM' => 4, 'M' => 4, 'LARGE' => 5, 'L' => 5,
        'XLARGE' => 6, 'XL' => 6, 'XXLARGE' => 7, 'XXL' => 7, '2XL' => 7, 'XXXLARGE' => 8, 'XXXL' => 8, '3XL' => 8, 'ONE SIZE' => 9, 'ONESIZE' => 9];

    public static function isNested(array $rows): bool
    {
        $first = reset($rows);
        return is_array($first) && isset($first['HEADER']) && is_array($first['HEADER']);
    }

    /** Κλειδί παραλλαγής για απόθεμα / κατανομή: MTRL αν δεν υπάρχουν διαστάσεις, αλλιώς MTRL·10⁹ + dim1·10⁶ + dim2·10³ + dim3. */
    public static function sku(int $mtrl, int $d1 = 0, int $d2 = 0, int $d3 = 0): int
    {
        if ($d1 <= 0 && $d2 <= 0 && $d3 <= 0) {
            return $mtrl;
        }
        return $mtrl * 1_000_000_000 + min($d1, 999) * 1_000_000 + min($d2, 999) * 1_000 + min($d3, 999);
    }

    /** @return list<array<string,mixed>> */
    public static function flatten(array $list): array
    {
        $rows = [];
        $seen = [];
        foreach ($list as $o) {
            $h = (array) ($o['HEADER'] ?? []);
            $findoc = (int) ($o['FINDOC'] ?? $h['FINDOC'] ?? 0);
            if ($findoc <= 0 || isset($seen[$findoc])) {
                continue;
            }
            $seen[$findoc] = true;
            $pay = (string) ($h['PaymentDesc'] ?? '');
            $isCod = (bool) preg_match('/αντικαταβολ|\bcod\b/iu', $pay);
            // Ρητά πεδία μεταφορέα (αν υπάρχουν) υπερισχύουν της περιγραφής πληρωμής
            $bnPay = strtolower(trim((string) ($h['BoxNowPaymentMode'] ?? '')));
            $acsSvc = array_values(array_filter(array_map('trim', preg_split('/[,;\s]+/', strtoupper((string) ($h['AcsServices'] ?? ''))))));
            if ($bnPay === 'cod' || in_array('COD', $acsSvc, true)) {
                $isCod = true;
            } elseif ($bnPay === 'prepaid' || ($acsSvc !== [] && !in_array('COD', $acsSvc, true))) {
                $isCod = false;
            }
            $opts = array_filter([
                'acs_services' => $acsSvc ? implode(',', $acsSvc) : null,
                'acs_cod_way' => isset($h['AcsCodPaymentWay']) && $h['AcsCodPaymentWay'] !== '' ? (int) $h['AcsCodPaymentWay'] : null,
                'boxnow_size' => (int) ($h['BoxNowSize'] ?? 0) > 0 ? (int) $h['BoxNowSize'] : null,
                'boxnow_payment' => in_array($bnPay, ['cod', 'prepaid'], true) ? $bnPay : null,
            ], static fn($v) => $v !== null);
            $time = trim((string) ($h['Time'] ?? $h['TIME'] ?? ''));
            $locker = trim((string) self::pick($h, ['BoxNowLockerId', 'LockerId', 'LockerID', 'LOCKER_ID'], ''));
            $carrier = (int) ($h['CarrierId'] ?? 0);
            $shipId = trim((string) self::pick($h, ['ShipmentId', 'ShipmentID', 'ShipmentCode', 'SHIPMENT', 'Shipment'], ''));
            $shipName = trim((string) self::pick($h, ['ShipmentDesc', 'ShipmentName', 'ShipmentDescr', 'SHIPMENTNAME', 'SHIPMENT_NAME'], '')) ?: null;
            $shipCode = $shipId !== '' && $shipId !== '0' ? 'S:' . $shipId : ($shipName !== null ? 'S:' . mb_substr($shipName, 0, 26) : null);
            $comments = implode(' · ', array_filter(array_map(static fn($v) => trim((string) $v), [$h['Comments'] ?? '', $h['VoucherComments'] ?? ''])));
            $head = [
                'FINDOC' => $findoc,
                'FINCODE' => (string) self::pick($h, ['OrderId', 'OrderID', 'ORDERID', 'OrderNo', 'ORDERNO', 'OrderNumber', 'FINCODE', 'FinCode', 'DocCode'], (string) $findoc),
                'TRNDATE' => isset($h['TRNDATE']) ? substr((string) $h['TRNDATE'], 0, 10) . (preg_match('/^\d{1,2}:\d{2}(:\d{2})?$/', $time) ? ' ' . $time : '') : null,
                'TRDR' => isset($h['CustomerId']) ? (int) $h['CustomerId'] : null,
                'CUST_CODE' => $h['CustomerCode'] ?? null, 'CUST_NAME' => $h['CustomerName'] ?? null, 'EMAIL' => $h['CustomerEmail'] ?? null,
                'PHONE' => self::pick($h, ['CustomerPhone', 'CustomerMobile', 'Phone', 'Mobile', 'PHONE']),
                'SHIP_ADDRESS' => self::pick($h, ['ShipAddress', 'ShippingAddress', 'Address', 'SHIP_ADDRESS']),
                'SHIP_CITY' => self::pick($h, ['ShipCity', 'City', 'SHIP_CITY']),
                'SHIP_ZIP' => self::pick($h, ['ShipZip', 'Zip', 'ZipCode', 'SHIP_ZIP']),
                'LOCKER_ID' => $locker !== '' && $locker !== '0' ? $locker : null,
                'CARRIER_OPTS' => $opts ?: null,
                // Χωρίς μεταφορέα: ο τρόπος αποστολής (π.χ. παραλαβή από κατάστημα) — κωδικός «S:<id>»
                'COURIER_CODE' => $carrier > 0 ? (string) $carrier : $shipCode,
                'SERIES' => (int) self::pick($h, ['SERIES', 'Series'], 0) ?: null,
                'SHIPMENT_ID' => $shipId !== '' && $shipId !== '0' ? $shipId : null,
                'COURIER_NAME' => $carrier > 0 ? (trim((string) ($h['CarrierDesc'] ?? '')) ?: null) : $shipName,
                'PAYMENT_NAME' => $pay ?: null,
                'COD_AMOUNT' => isset($h['CodAmount']) ? (float) $h['CodAmount'] : ($isCod ? round((float) ($h['TotalAmount'] ?? 0), 2) : 0.0),
                'COMMENTS' => $comments !== '' ? $comments : null,
                'PRIORITY' => 0,
                'PARCELS' => max(1, (int) ($h['VoucherPieces'] ?? 1)),
                'TOTAL' => (float) ($h['TotalAmount'] ?? 0),
                // Πρόσθετα πεδία (Ρυθμίσεις: sync.extra_keys), π.χ. custom CCC… της επεξεργασίας παραγγελιών
                'EXTRA' => \App\Services\OrderSync::extra($h),
            ];
            $lineSeen = [];
            $n = 0;
            foreach ((array) ($o['DETAILS'] ?? []) as $d) {
                $ml = (int) ($d['MTRLINES'] ?? 0);
                if ($ml <= 0 || isset($lineSeen[$ml])) {
                    continue;
                }
                $lineSeen[$ml] = true;
                $mtrl = (int) ($d['MTRL'] ?? 0);
                [$d1, $d2, $d3] = [(int) ($d['MtrDim1'] ?? 0), (int) ($d['MtrDim2'] ?? 0), (int) ($d['MtrDim3'] ?? 0)];
                $size = trim((string) ($d['SIZE'] ?? ''));
                $qty = (float) ($d['QTY1'] ?? 0);
                $st = \App\Services\Stores::parse($d);
                $rows[] = $head + [
                    'MTRLINES' => $ml, 'LINENUM' => ++$n,
                    'MTRL' => self::sku($mtrl, $d1, $d2, $d3), 'ERP_MTRL' => $mtrl, 'DIM1' => $d1, 'DIM2' => $d2, 'DIM3' => $d3,
                    'ITEM_CODE' => (string) self::pick($d, ['SKU', 'Sku', 'sku'], $d['CODE1'] ?? $d['CODE'] ?? $mtrl), 'ITEM_NAME' => $d['MtrlName'] ?? null,
                    'BARCODE' => self::pick($d, ['BARCODE', 'Barcode', 'CODE2']),
                    'MODEL_CODE' => (string) ($d['CODE1'] ?? $mtrl), 'COLOR_NAME' => $d['COLORCODE'] ?? null, 'SIZE_NAME' => $size ?: null,
                    'SIZE_SORT' => self::SIZE_ORDER[mb_strtoupper($size)] ?? 0,
                    'CATEGORY_NAME' => self::pick($d, ['CategoryName', 'CATEGORY_NAME', 'SeasonCode']),
                    // Θέση του είδους στην αποθήκη (ItemPosition του GetOrdersPicking)
                    'BIN' => (($bin = trim((string) self::pick($d, ['ItemPosition', 'ITEMPOSITION', 'itemPosition', 'BIN', 'Bin', 'Location'], ''))) !== '' ? $bin : null),
                    'IMAGE_URL' => self::imageUrl(self::pick($d, ['ImageURL', 'ImageUrl', 'IMAGE_URL', 'IMAGEURL', 'imageUrl', 'image_url'])),
                    'QTY_ORDERED' => $qty, 'QTY_OPEN' => isset($d['QTYOPEN']) ? (float) $d['QTYOPEN'] : $qty,
                    'PRICE' => (float) ($d['PRICE'] ?? 0), 'LINEVAL' => (float) ($d['LINEVAL'] ?? 0),
                    'STOCK' => $st[0],
                    // Άλλοι χώροι (Qty2000, Qty4000…): μόνο ενημερωτικά
                    'STORES' => $st[1] ?: null,
                ];
            }
        }
        return array_values(array_map(static fn($r) => array_filter($r, static fn($v) => $v !== null), $rows));
    }

    /** URL εικόνας από το SoftOne: μόνο http(s), χωρίς κενά, έως 500 χαρακτήρες. */
    private static function imageUrl(mixed $v): ?string
    {
        $v = trim((string) $v);
        if ($v === '') {
            return null;
        }
        if (str_starts_with($v, '//')) {
            $v = 'https:' . $v;
        }
        $v = str_replace(' ', '%20', $v);
        return preg_match('#^https?://[^\s"<>]+$#i', $v) && strlen($v) <= 500 ? $v : null;
    }

    private static function pick(array $a, array $keys, mixed $default = null): mixed
    {
        foreach ($keys as $k) {
            if (isset($a[$k]) && trim((string) $a[$k]) !== '') {
                return $a[$k];
            }
        }
        return $default;
    }
}
