<?php
declare(strict_types=1);

/**
 * Παρακολούθηση αποστολών (track) ανά μεταφορέα, με ψεύτικο δίκτυο (Http::$fake).
 * Γίνεται require από το tests/run.php μέσα στο κύριο try· χρησιμοποιεί τη check().
 */

use App\Carriers\Http;
use App\Carriers\TrackUtil;

echo "▶ Παρακολούθηση αποστολών μεταφορέων\n";

$soapEnv = static fn(string $inner): string => '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>' . $inner . '</soap:Body></soap:Envelope>';
$json = static fn(mixed $d, int $st = 200): array => [$st, (string) json_encode($d, JSON_UNESCAPED_UNICODE), 'application/json'];
$soapAction = static function (array $headers): string {
    foreach ($headers as $h) {
        if (stripos($h, 'SOAPAction:') === 0) {
            return trim(substr($h, 11), " \"");
        }
    }
    return '';
};
$trk = static function (callable $fn): array {
    try {
        return $fn();
    } catch (\Throwable $e) {
        return ['status' => 'EXCEPTION', 'text' => $e->getMessage(), 'at' => null];
    }
};

try {
    // ── Βοηθητικά ──
    check('TrackUtil: ISO UTC → ώρα Ελλάδας', TrackUtil::time('2026-12-18T09:15:00.123Z') === '2026-12-18 11:15:00');
    check('TrackUtil: YYYYMMDD + HHMM', TrackUtil::time('20261218 1120') === '2026-12-18 11:20:00');
    check('TrackUtil: κενή / .NET ελάχιστη ημερομηνία → null', TrackUtil::time('') === null && TrackUtil::time('0001-01-01T00:00:00') === null);
    check('TrackUtil: «ΑΠΟΤΥΧΙΑ ΠΑΡΑΔΟΣΗΣ» είναι failed, όχι delivered', TrackUtil::guess('Αποτυχία παράδοσης - απών') === 'failed');
    check('TrackUtil: «Η ΑΠΟΣΤΟΛΗ ΠΑΡΑΔΟΘΗΚΕ» είναι delivered', TrackUtil::guess('Η ΑΠΟΣΤΟΛΗ ΠΑΡΑΔΟΘΗΚΕ') === 'delivered');

    // ── ACS ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($json): array {
        $alias = json_decode((string) $body, true)['ACSAlias'] ?? '';
        if ($alias === 'ACS_Trackingsummary') {
            return $json(['ACSExecution_HasError' => false, 'ACSExecutionErrorMessage' => '', 'ACSOutputResponce' => [
                'ACSValueOutput' => [['Error_Message' => null]],
                'ACSTableOutput' => ['Table_Data' => [['voucher_no' => '7400000001', 'pickup_date' => '2026-12-17T00:00:00', 'delivery_flag' => 0, 'returned_flag' => 0,
                    'delivery_date' => null, 'non_delivery_reason_code' => 'ΑΣ1', 'delivery_info' => 'ΑΠΩΝ ΠΑΡΑΛΗΠΤΗΣ - ΕΙΔΟΠΟΙΗΤΗΡΙΟ', 'shipment_status' => 3]]]]]);
        }
        if ($alias === 'ACS_TrackingDetails') {
            return $json(['ACSExecution_HasError' => false, 'ACSOutputResponce' => ['ACSValueOutput' => [['Error_Message' => null]], 'ACSTableOutput' => ['Table_Data' => [
                ['checkpoint_date_time' => '2026-12-17T14:29:39.07', 'checkpoint_action' => 'ΠΑΡΑΛΑΒΗ ΑΠΟ ΑΠΟΣΤΟΛΕΑ', 'checkpoint_location' => 'ΑΘΗΝΑ', 'checkpoint_notes' => ' '],
                ['checkpoint_date_time' => '2026-12-18T10:52:45.137', 'checkpoint_action' => 'ΑΦΙΞΗ ΣΕ ΚΑΤΑΣΤΗΜΑ', 'checkpoint_location' => 'ΘΕΣΣΑΛΟΝΙΚΗ', 'checkpoint_notes' => ' '],
            ]]]]);
        }
        return [500, '', 'text/plain'];
    };
    $acs = new \App\Carriers\AcsCarrier(['api_key' => 'k', 'company_id' => 'c', 'company_password' => 'p', 'user_id' => 'u', 'user_password' => 'p', 'billing_code' => 'b']);
    $t = $trk(fn() => $acs->track(['number' => '7400000001']));
    check('ACS: απών → failed', $t['status'] === 'failed', json_encode($t, JSON_UNESCAPED_UNICODE));
    check('ACS: κείμενο από delivery_info, ώρα τελευταίας κίνησης', $t['text'] === 'ΑΠΩΝ ΠΑΡΑΛΗΠΤΗΣ - ΕΙΔΟΠΟΙΗΤΗΡΙΟ' && $t['at'] === '2026-12-18 10:52:45', json_encode($t, JSON_UNESCAPED_UNICODE));
    check('ACS: κινήσεις νεότερη πρώτη', ($t['events'][0]['place'] ?? '') === 'ΘΕΣΣΑΛΟΝΙΚΗ' && count($t['events'] ?? []) === 2);
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($json): array {
        return $json(['ACSExecution_HasError' => false, 'ACSOutputResponce' => ['ACSValueOutput' => [['Error_Message' => 'No Acs shipment found']]]]);
    };
    $t = $trk(fn() => $acs->track(['number' => '7400000002']));
    check('ACS: voucher που δεν παραλήφθηκε ακόμη → created', $t['status'] === 'created', json_encode($t, JSON_UNESCAPED_UNICODE));

    // ── BOX NOW ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($json): array {
        if (str_ends_with($url, '/api/v1/auth-sessions')) {
            return $json(['access_token' => 'tok', 'expires_in' => 3600, 'token_type' => 'Bearer']);
        }
        if (str_contains($url, '/api/v1/parcels?parcelId=9219709201')) {
            return $json(['pagination' => [], 'count' => 1, 'data' => [['id' => '9219709201', 'state' => 'in-final-destination', 'events' => [
                ['type' => 'new', 'createTime' => '2026-12-17T08:00:00.000Z'],
                ['type' => 'in-depot', 'locationDisplayName' => 'BOX NOW Depot Αθήνα', 'createTime' => '2026-12-17T15:00:00.000Z'],
                ['type' => 'final-destination', 'locationDisplayName' => 'AB Βασιλόπουλος Χαλάνδρι', 'postalCode' => '152 31', 'createTime' => '2026-12-18T09:15:00.123Z'],
            ]]]]);
        }
        return $json(['data' => []]);
    };
    $bn = new \App\Carriers\BoxNowCarrier(['client_id' => 'id', 'client_secret' => 's', 'origin' => '2']);
    $t = $trk(fn() => $bn->track(['number' => '9219709201']));
    check('BOX NOW: στο locker → locker', $t['status'] === 'locker', json_encode($t, JSON_UNESCAPED_UNICODE));
    check('BOX NOW: ώρα UTC → Ελλάδας, κείμενο με σημείο', $t['at'] === '2026-12-18 11:15:00' && str_contains($t['text'], 'Χαλάνδρι'), json_encode($t, JSON_UNESCAPED_UNICODE));
    check('BOX NOW: 3 κινήσεις χωρίς εσωτερικά πεδία', count($t['events'] ?? []) === 3 && !isset($t['events'][0]['type']));
    $t = $trk(fn() => $bn->track(['number' => '0000000000']));
    check('BOX NOW: άγνωστο δέμα → σφάλμα', $t['status'] === 'EXCEPTION');

    // ── ΕΛΤΑ Courier ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($soapEnv): array {
        if (str_contains((string) $body, 'xmlns="/PELTT01"') && str_contains((string) $body, '<wpel_vg>EL123456789GR</wpel_vg>')) {
            return [200, $soapEnv('<ns:READResponse xmlns:ns="/PELTT01"><ns:st_flag>0</ns:st_flag><ns:st_title/>'
                . '<ns:pod_date>20261218</ns:pod_date><ns:pod_time>1120</ns:pod_time><ns:pod_name>ΠΑΠΑΔΟΠΟΥΛΟΣ</ns:pod_name>'
                . '<ns:web_status><ns:web_date>20261218</ns:web_date><ns:web_time>1120</ns:web_time><ns:web_station>ΠΑΤΡΑ</ns:web_station><ns:web_status_title>ΑΠΟΣΤΟΛΗ ΠΑΡΑΔΟΘΗΚΕ</ns:web_status_title></ns:web_status>'
                . '<ns:web_status><ns:web_date>20261217</ns:web_date><ns:web_time>0905</ns:web_time><ns:web_station>ΑΘΗΝΑ</ns:web_station><ns:web_status_title>ΠΑΡΑΛΑΒΗ ΑΠΟΣΤΟΛΗΣ</ns:web_status_title></ns:web_status>'
                . '<ns:web_status_counter>2</ns:web_status_counter></ns:READResponse>'), 'text/xml'];
        }
        return [200, $soapEnv('<ns:READResponse xmlns:ns="/PELTT01"><ns:st_flag>1</ns:st_flag><ns:st_title>ΔΕΝ ΒΡΕΘΗΚΕ ΑΠΟΣΤΟΛΗ</ns:st_title></ns:READResponse>'), 'text/xml'];
    };
    $elta = new \App\Carriers\EltaCarrier(['user_code' => '9999999', 'user_pass' => 'x', 'apost_code' => '0101010005']);
    $t = $trk(fn() => $elta->track(['number' => 'EL123456789GR']));
    check('ΕΛΤΑ: pod_date → delivered', $t['status'] === 'delivered' && $t['text'] === 'ΑΠΟΣΤΟΛΗ ΠΑΡΑΔΟΘΗΚΕ', json_encode($t, JSON_UNESCAPED_UNICODE));
    check('ΕΛΤΑ: ώρα από web_date/web_time', $t['at'] === '2026-12-18 11:20:00' && count($t['events'] ?? []) === 2, json_encode($t, JSON_UNESCAPED_UNICODE));
    $t = $trk(fn() => $elta->track(['number' => 'XX000000000GR']));
    check('ΕΛΤΑ: st_flag ≠ 0 → σφάλμα', $t['status'] === 'EXCEPTION' && str_contains($t['text'], 'ΔΕΝ ΒΡΕΘΗΚΕ'), $t['text']);

    // ── Γενική Ταχυδρομική ──
    $gns = 'http://voucher.taxydromiki.gr/JobServicesV2.asmx';
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($soapEnv, $soapAction, $gns): array {
        $a = $soapAction($h);
        if (str_ends_with($a, '/Authenticate')) {
            return [200, $soapEnv("<AuthenticateResponse xmlns=\"{$gns}\"><AuthenticateResult><Result>0</Result><Key>KEY1</Key></AuthenticateResult></AuthenticateResponse>"), 'text/xml'];
        }
        if (str_ends_with($a, '/TrackAndTrace')) {
            return [200, $soapEnv("<TrackAndTraceResponse xmlns=\"{$gns}\"><TrackAndTraceResult><Result>0</Result><Checkpoints>"
                . '<Checkpoint><Status>ΠΑΡΑΛΑΒΗ ΑΠΟ ΑΠΟΣΤΟΛΕΑ</Status><StatusCode>C_A1</StatusCode><StatusDate>2026-12-17T16:10:00</StatusDate><Shop>ΑΘΗΝΑ</Shop><Latitude>0</Latitude><Longitude>0</Longitude></Checkpoint>'
                . '<Checkpoint><Status>ΑΝΑΘΕΣΗ ΣΕ ΔΙΑΝΟΜΕΑ ΓΙΑ ΠΑΡΑΔΟΣΗ</Status><StatusCode>C_D1</StatusCode><StatusDate>2026-12-18T08:30:00</StatusDate><Shop>ΛΑΡΙΣΑ</Shop><Latitude>0</Latitude><Longitude>0</Longitude></Checkpoint>'
                . '</Checkpoints><Status>ΣΕ ΔΙΑΝΟΜΗ</Status><DeliveryDate>0001-01-01T00:00:00</DeliveryDate><Consignee/><ReturningServiceVoucher/><DeliveredAt/></TrackAndTraceResult></TrackAndTraceResponse>'), 'text/xml'];
        }
        return [500, '', 'text/plain'];
    };
    $gen = new \App\Carriers\GenikiCarrier(['username' => 'u', 'password' => 'p', 'app_key' => 'k', 'env' => 'test']);
    $t = $trk(fn() => $gen->track(['number' => '4000000001']));
    check('Γενική: σε διανομή → out', $t['status'] === 'out', json_encode($t, JSON_UNESCAPED_UNICODE));
    check('Γενική: ώρα & κινήσεις', $t['at'] === '2026-12-18 08:30:00' && ($t['events'][0]['place'] ?? '') === 'ΛΑΡΙΣΑ' && !isset($t['events'][0]['code']), json_encode($t, JSON_UNESCAPED_UNICODE));

    // ── Speedex ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($soapEnv, $soapAction): array {
        $a = $soapAction($h);
        if ($a === 'https://spdxws.gr/CreateSession') {
            return [200, $soapEnv('<CreateSessionResponse xmlns="https://spdxws.gr/"><sessionId>S1</sessionId><returnCode>1</returnCode><returnMessage>OK.</returnMessage></CreateSessionResponse>'), 'text/xml'];
        }
        if ($a === 'https://spdxws.gr/GetTraceByVoucher') {
            return [200, $soapEnv('<GetTraceByVoucherResponse xmlns="https://spdxws.gr/"><checkpoints>'
                . '<Checkpoint><Branch>ΑΘΗΝΑ</Branch><BranchID>01</BranchID><CheckpointDate>2026-12-17T18:00:00</CheckpointDate><StatusCode>40</StatusCode><StatusDesc>ΕΞΑΓΩΓΗ ΑΠΟ ΚΑΤΑΣΤΗΜΑ</StatusDesc><StatusDescENU>DEPARTED FROM STORE</StatusDescENU><VoucherID>700000000001</VoucherID></Checkpoint>'
                . '<Checkpoint><Branch>ΗΡΑΚΛΕΙΟ</Branch><BranchID>71</BranchID><CheckpointDate>2026-12-19T12:45:00</CheckpointDate><StatusCode>00</StatusCode><StatusDesc>Η ΑΠΟΣΤΟΛΗ ΠΑΡΑΔΟΘΗΚΕ</StatusDesc><StatusDescENU>DELIVERED</StatusDescENU><VoucherID>700000000001</VoucherID></Checkpoint>'
                . '</checkpoints><returnCode>1</returnCode><returnMessage>OK.</returnMessage><relatedConsignmentNumber/></GetTraceByVoucherResponse>'), 'text/xml'];
        }
        return [500, '', 'text/plain'];
    };
    $spx = new \App\Carriers\SpeedexCarrier(['username' => 'u', 'password' => 'p', 'customer_id' => 'c', 'agreement_id' => 'a', 'env' => 'test']);
    $t = $trk(fn() => $spx->track(['number' => '700000000001']));
    check('Speedex: παραδόθηκε → delivered', $t['status'] === 'delivered' && $t['text'] === 'Η ΑΠΟΣΤΟΛΗ ΠΑΡΑΔΟΘΗΚΕ' && $t['at'] === '2026-12-19 12:45:00', json_encode($t, JSON_UNESCAPED_UNICODE));
    check('Speedex: κινήσεις χωρίς εσωτερικά πεδία', count($t['events'] ?? []) === 2 && !isset($t['events'][0]['gr']));

    // ── Courier Center / Ταχυδέμα (Qualco) ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($json): array {
        if (str_ends_with($url, '/Tracking')) {
            return $json(['Result' => 'Success', 'TrackingList' => [
                ['Type' => 'PICKUP', 'ExecutedOn' => '2026-12-17T17:20:00', 'Note' => 'Παραλαβή αποστολής', 'StationName' => 'Αθήνα'],
                ['Type' => 'POD', 'ExecutedOn' => '2026-12-18T13:05:00', 'Note' => 'Η αποστολή παραδόθηκε στον παραλήπτη', 'StationName' => 'Πάτρα', 'PODConsigneeName' => 'Γ. Παπαδόπουλος'],
                ['Type' => 'ASSIGN', 'ExecutedOn' => '2026-12-18T08:00:00', 'Note' => 'Ανάθεση αποστολής για παράδοση σε διανομέα', 'StationName' => 'Πάτρα'],
            ]]);
        }
        return $json(['Result' => 'Failure', 'Errors' => [['Message' => 'not found']]], 400);
    };
    $cc = new \App\Carriers\QualcoCarrier('COURIERCENTER', ['username' => 'u', 'password' => 'p', 'api_key' => 'k', 'account' => 'a']);
    $t = $trk(fn() => $cc->track(['number' => 'CC0000001']));
    check('Courier Center: POD → delivered', $t['status'] === 'delivered' && $t['at'] === '2026-12-18 13:05:00', json_encode($t, JSON_UNESCAPED_UNICODE));
    check('Courier Center: κείμενο με παραλήπτη, ταξινόμηση κινήσεων', str_contains($t['text'], 'Γ. Παπαδόπουλος') && ($t['events'][2]['place'] ?? '') === 'Αθήνα', json_encode($t, JSON_UNESCAPED_UNICODE));

    // ── Skroutz Last Mile ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($json): array {
        if (str_ends_with($url, '/api/v1/shipment/track/SKR123')) {
            return $json(['success' => true, 'status_description' => 'at_locker', 'courier_notes' => '', 'picked_up_at' => '2026-12-17T10:00:00+00:00',
                'delivered_at' => null, 'updated_at' => '2026-12-18T07:40:00+00:00', 'expected_day_of_delivery' => null, 'shipping_order_id' => '555']);
        }
        return $json(['success' => false, 'error_code' => 404, 'error_description' => 'Not found'], 404);
    };
    $sk = new \App\Carriers\SkroutzCarrier(['api_url' => 'https://staging-api.skroutzdelivery.gr', 'api_key' => 'k', 'pickup_location' => 'P1']);
    $t = $trk(fn() => $sk->track(['number' => 'SKR123']));
    check('Skroutz: at_locker → locker', $t['status'] === 'locker' && $t['at'] === '2026-12-18 09:40:00', json_encode($t, JSON_UNESCAPED_UNICODE));
    $t = $trk(fn() => $sk->track(['number' => 'NOPE']));
    check('Skroutz: άγνωστο → σφάλμα', $t['status'] === 'EXCEPTION' && str_contains($t['text'], 'Not found'), $t['text']);

    // ── DHL Express ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($json): array {
        if (str_contains($url, '/shipments/1234567890/tracking')) {
            return $json(['shipments' => [['shipmentTrackingNumber' => '1234567890', 'status' => 'Success', 'events' => [
                ['date' => '2026-12-17', 'time' => '18:00:00', 'GMTOffset' => '+01:00', 'typeCode' => 'PU', 'description' => 'Shipment picked up', 'serviceArea' => [['code' => 'FRA', 'description' => 'Frankfurt - Germany']]],
                ['date' => '2026-12-18', 'time' => '13:06:00', 'GMTOffset' => '+01:00', 'typeCode' => 'NH', 'description' => 'Delivery attempted; recipient not home', 'serviceArea' => [['code' => 'ATH', 'description' => 'Athens - Greece']]],
            ]]]]);
        }
        return $json(['title' => 'Not Found', 'status' => 404, 'detail' => 'No shipment found'], 404);
    };
    $dhl = new \App\Carriers\DhlCarrier(['api_key' => 'k', 'api_secret' => 's', 'account' => '1', 'sender_zip' => '10431', 'sender_city' => 'Athens']);
    $t = $trk(fn() => $dhl->track(['number' => '1234567890']));
    check('DHL: NH → failed, ώρα με GMTOffset', $t['status'] === 'failed' && $t['at'] === '2026-12-18 14:06:00', json_encode($t, JSON_UNESCAPED_UNICODE));
    $t = $trk(fn() => $dhl->track(['number' => '999']));
    check('DHL: 404 → σφάλμα', $t['status'] === 'EXCEPTION' && str_contains($t['text'], 'No shipment found'), $t['text']);

    // ── UPS ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($json): array {
        if (str_ends_with($url, '/security/v1/oauth/token')) {
            return $json(['access_token' => 'tok', 'expires_in' => '14399']);
        }
        if (str_contains($url, '/api/track/v1/details/1Z999AA10123456784')) {
            return $json(['trackResponse' => ['shipment' => [['inquiryNumber' => '1Z999AA10123456784', 'package' => [[
                'trackingNumber' => '1Z999AA10123456784',
                'currentStatus' => ['description' => 'Out For Delivery Today', 'code' => '072'],
                'activity' => [
                    ['location' => ['address' => ['city' => 'ATHENS', 'countryCode' => 'GR']], 'status' => ['type' => 'I', 'description' => 'Out For Delivery Today', 'code' => 'OT', 'statusCode' => '072'],
                        'date' => '20261218', 'time' => '073000', 'gmtDate' => '20261218', 'gmtOffset' => '+02:00', 'gmtTime' => '05:30:00'],
                    ['location' => ['address' => ['city' => 'KOELN', 'countryCode' => 'DE']], 'status' => ['type' => 'I', 'description' => 'Departed from Facility', 'code' => 'DP', 'statusCode' => '005'],
                        'date' => '20261217', 'time' => '220000', 'gmtDate' => '20261217', 'gmtOffset' => '+01:00', 'gmtTime' => '21:00:00'],
                ],
            ]]]]]]);
        }
        return [500, '', 'text/plain'];
    };
    $ups = new \App\Carriers\UpsCarrier(['client_id' => 'i', 'client_secret' => 's', 'account' => 'A1', 'sender_zip' => '10431', 'sender_city' => 'Athens']);
    $t = $trk(fn() => $ups->track(['number' => '1Z999AA10123456784']));
    check('UPS: Out For Delivery → out', $t['status'] === 'out' && $t['at'] === '2026-12-18 07:30:00', json_encode($t, JSON_UNESCAPED_UNICODE));
    check('UPS: κινήσεις με τόπο', ($t['events'][1]['place'] ?? '') === 'KOELN, DE');

    // ── FedEx ──
    Http::$fake = static function (string $m, string $url, array $h, ?string $body) use ($json): array {
        if (str_ends_with($url, '/oauth/token')) {
            return $json(['access_token' => 'tok', 'token_type' => 'bearer', 'expires_in' => 3599]);
        }
        if (str_ends_with($url, '/track/v1/trackingnumbers')) {
            $no = json_decode((string) $body, true)['trackingInfo'][0]['trackingNumberInfo']['trackingNumber'] ?? '';
            if ($no !== '794843185271') {
                return $json(['output' => ['completeTrackResults' => [['trackingNumber' => $no, 'trackResults' => [['trackingNumberInfo' => ['trackingNumber' => $no],
                    'error' => ['code' => 'TRACKING.TRACKINGNUMBER.NOTFOUND', 'message' => 'Tracking number cannot be found.']]]]]]]);
            }
            return $json(['transactionId' => 't', 'output' => ['completeTrackResults' => [['trackingNumber' => $no, 'trackResults' => [[
                'latestStatusDetail' => ['code' => 'DL', 'derivedCode' => 'DL', 'statusByLocale' => 'Delivered', 'description' => 'Delivered', 'scanLocation' => ['city' => 'ATHENS', 'countryCode' => 'GR']],
                'dateAndTimes' => [['type' => 'ACTUAL_DELIVERY', 'dateTime' => '2026-12-18T12:01:00+02:00']],
                'scanEvents' => [
                    ['date' => '2026-12-18T12:01:00+02:00', 'eventType' => 'DL', 'eventDescription' => 'Delivered', 'derivedStatusCode' => 'DL', 'scanLocation' => ['city' => 'ATHENS', 'countryCode' => 'GR']],
                    ['date' => '2026-12-17T08:00:00+01:00', 'eventType' => 'DP', 'eventDescription' => 'Departed FedEx location', 'derivedStatusCode' => 'IT', 'scanLocation' => ['city' => 'PARIS', 'countryCode' => 'FR']],
                ],
            ]]]]]]);
        }
        return [500, '', 'text/plain'];
    };
    $fdx = new \App\Carriers\FedexCarrier(['client_id' => 'i', 'client_secret' => 's', 'account' => 'A1', 'sender_zip' => '10431', 'sender_city' => 'Athens']);
    $t = $trk(fn() => $fdx->track(['number' => '794843185271']));
    check('FedEx: DL → delivered', $t['status'] === 'delivered' && $t['text'] === 'Delivered' && $t['at'] === '2026-12-18 12:01:00', json_encode($t, JSON_UNESCAPED_UNICODE));
    $t = $trk(fn() => $fdx->track(['number' => '000']));
    check('FedEx: άγνωστος αριθμός → σφάλμα', $t['status'] === 'EXCEPTION' && str_contains($t['text'], 'NOTFOUND'), $t['text']);
} finally {
    Http::$fake = null;
}
