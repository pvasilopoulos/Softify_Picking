<?php
declare(strict_types=1);

namespace App\Carriers;

/**
 * Κλήσεις HTTP προς τους μεταφορείς (cURL, πιστοποιητικά από το Windows CA store).
 * Στα tests το $fake αντικαθιστά το δίκτυο: fn(string $method, string $url, array $headers, ?string $body): array{0:int,1:string,2:string}
 */
final class Http
{
    /** @var null|callable */
    public static $fake = null;

    /** @return array{status:int, body:string, type:string} */
    public static function send(string $method, string $url, array $headers = [], ?string $body = null, int $timeout = 30): array
    {
        if (self::$fake) {
            [$status, $resp, $type] = (self::$fake)($method, $url, $headers, $body) + [200, '', 'application/json'];
            return ['status' => $status, 'body' => $resp, 'type' => $type];
        }
        $ch = curl_init($url);
        $opts = [
            CURLOPT_CUSTOMREQUEST => $method, CURLOPT_RETURNTRANSFER => true, CURLOPT_HTTPHEADER => $headers,
            CURLOPT_CONNECTTIMEOUT => 10, CURLOPT_TIMEOUT => $timeout, CURLOPT_FOLLOWLOCATION => false, CURLOPT_ENCODING => '',
        ];
        if (defined('CURLSSLOPT_NATIVE_CA')) {
            $opts[CURLOPT_SSL_OPTIONS] = CURLSSLOPT_NATIVE_CA;
        }
        if ($body !== null) {
            $opts[CURLOPT_POSTFIELDS] = $body;
        }
        curl_setopt_array($ch, $opts);
        $resp = curl_exec($ch);
        if ($resp === false) {
            $err = curl_error($ch);
            $timedOut = curl_errno($ch) === CURLE_OPERATION_TIMEDOUT;
            curl_close($ch);
            throw new CarrierException(($timedOut ? 'Ο μεταφορέας δεν απάντησε εγκαίρως' : 'Αποτυχία σύνδεσης με τον μεταφορέα') . ": $err", $timedOut);
        }
        $status = (int) curl_getinfo($ch, CURLINFO_RESPONSE_CODE);
        $type = (string) curl_getinfo($ch, CURLINFO_CONTENT_TYPE);
        curl_close($ch);
        return ['status' => $status, 'body' => (string) $resp, 'type' => $type];
    }

    /**
     * Κλήση SOAP 1.1 (document/literal) με χειροποίητο φάκελο. $fields: [όνομα => τιμή | λίστα | πίνακας] με τη σειρά του WSDL.
     * Επιστρέφει το σώμα της απάντησης ως SimpleXMLElement χωρίς namespaces (το στοιχείο μέσα στο <Body>).
     * @return array{status:int, body:string, xml:?\SimpleXMLElement}
     */
    public static function soap(string $url, string $action, string $method, string $ns, array $fields, int $timeout = 45): array
    {
        $env = '<?xml version="1.0" encoding="utf-8"?><soap:Envelope xmlns:soap="http://schemas.xmlsoap.org/soap/envelope/"><soap:Body>'
            . '<' . $method . ' xmlns="' . htmlspecialchars($ns, ENT_XML1) . '">' . self::xml($fields) . '</' . $method . '></soap:Body></soap:Envelope>';
        $r = self::send('POST', $url, ['Content-Type: text/xml; charset=utf-8', 'SOAPAction: "' . $action . '"'], $env, $timeout);
        $r['xml'] = self::parseSoap($r['body']);
        return $r;
    }

    /** Στοιχεία XML από πίνακα: τιμή → <k>v</k> · λίστα → επανάληψη · πίνακας με κλειδιά → εμφωλευμένο. null παραλείπεται. */
    public static function xml(array $fields): string
    {
        $out = '';
        foreach ($fields as $k => $v) {
            if ($v === null) {
                continue;
            }
            if (is_array($v) && array_is_list($v)) {
                foreach ($v as $item) {
                    $out .= self::xml([$k => $item]);
                }
                continue;
            }
            $inner = is_array($v) ? self::xml($v) : htmlspecialchars(is_bool($v) ? ($v ? 'true' : 'false') : (string) $v, ENT_XML1 | ENT_QUOTES, 'UTF-8');
            $out .= "<{$k}>{$inner}</{$k}>";
        }
        return $out;
    }

    public static function parseSoap(string $body): ?\SimpleXMLElement
    {
        if (!str_contains($body, '<')) {
            return null;
        }
        // Αφαίρεση namespaces/προθεμάτων ώστε να διαβάζονται τα στοιχεία με απλά ονόματα
        $clean = preg_replace(['/(<\/?)[\w\-]+:/', '/\s+xmlns(:[\w\-]+)?="[^"]*"/', '/\s+[\w\-]+:[\w\-]+="[^"]*"/'], ['$1', '', ''], $body);
        $prev = libxml_use_internal_errors(true);
        $x = simplexml_load_string((string) $clean, \SimpleXMLElement::class, LIBXML_NONET);
        libxml_use_internal_errors($prev);
        if (!$x) {
            return null;
        }
        $b = $x->Body ?? null;
        if ($b && $b->children()->count()) {
            return $b->children()[0];
        }
        return $x;
    }

    public static function json(string $method, string $url, array $headers = [], ?array $payload = null, int $timeout = 30): array
    {
        $headers[] = 'Accept: application/json';
        if ($payload !== null) {
            $headers[] = 'Content-Type: application/json';
        }
        $r = self::send($method, $url, $headers, $payload === null ? null : json_encode($payload, JSON_UNESCAPED_UNICODE | JSON_PRESERVE_ZERO_FRACTION), $timeout);
        $r['data'] = json_decode($r['body'], true);
        return $r;
    }
}
