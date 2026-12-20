<?php
declare(strict_types=1);

namespace App\Services\Ai;

/**
 * Προστασία προσωπικών δεδομένων πριν σταλούν στο AI: ονόματα, τηλέφωνα και email γίνονται ψευδώνυμα
 * («Πελάτης#1», «Τηλ#1», «Email#1») και επανέρχονται στην απάντηση που βλέπει ο χρήστης.
 */
final class Pii
{
    /** Πεδία που αντικαθίστανται ολόκληρα, ανά πρόθεμα ψευδωνύμου. */
    private const FIELDS = ['customer_name' => 'Πελάτης', 'customer' => 'Πελάτης', 'phone' => 'Τηλ', 'email' => 'Email'];

    /** @var array<string,string> ψευδώνυμο → πραγματική τιμή */
    private array $map = [];
    /** @var array<string,string> πραγματική τιμή → ψευδώνυμο */
    private array $rev = [];
    private array $n = [];

    public function __construct(private bool $on = true)
    {
    }

    public static function make(): self
    {
        return new self(Ai::config()['pii'] === 'mask');
    }

    public function enabled(): bool
    {
        return $this->on;
    }

    private function alias(string $prefix, string $value): string
    {
        $key = $prefix . '|' . mb_strtolower(trim($value));
        if (!isset($this->rev[$key])) {
            $this->n[$prefix] = ($this->n[$prefix] ?? 0) + 1;
            $a = $prefix . '#' . $this->n[$prefix];
            $this->rev[$key] = $a;
            $this->map[$a] = $value;
        }
        return $this->rev[$key];
    }

    /** Ελεύθερο κείμενο: email και τηλέφωνα μέσα στο κείμενο. */
    public function text(?string $s): string
    {
        $s = (string) $s;
        if (!$this->on || $s === '') {
            return $s;
        }
        $s = (string) preg_replace_callback('/[A-Z0-9._%+-]+@[A-Z0-9.-]+\.[A-Z]{2,}/i', fn($m) => $this->alias('Email', $m[0]), $s);
        return (string) preg_replace_callback('/(?<!\d)(?:\+?30[\s-]?)?(?:69\d|2\d{2})[\s-]?\d{3}[\s-]?\d{4}(?!\d)/', fn($m) => $this->alias('Τηλ', $m[0]), $s);
    }

    /** Πίνακας (π.χ. γραμμή παραγγελίας): γνωστά πεδία σε ψευδώνυμα, σημειώσεις καθαρίζονται από email/τηλέφωνα. */
    public function row(array $r): array
    {
        if (!$this->on) {
            return $r;
        }
        foreach ($r as $k => $v) {
            if (is_array($v)) {
                $r[$k] = $this->row($v);
            } elseif (is_string($v) && $v !== '' && isset(self::FIELDS[$k])) {
                $r[$k] = $this->alias(self::FIELDS[$k], $v);
            } elseif (is_string($v) && in_array($k, ['comments', 'notes', 'note', 'remarks', 'text'], true)) {
                $r[$k] = $this->text($v);
            }
        }
        return $r;
    }

    /** Επαναφορά των πραγματικών τιμών στην απάντηση (μακρύτερα ψευδώνυμα πρώτα: «Πελάτης#12» πριν από «Πελάτης#1»). */
    public function restore(string $s): string
    {
        if (!$this->map) {
            return $s;
        }
        $keys = array_keys($this->map);
        usort($keys, static fn($a, $b) => mb_strlen($b) <=> mb_strlen($a));
        return strtr($s, array_combine($keys, array_map(fn($k) => $this->map[$k], $keys)));
    }

    /** Επαναφορά σε όλα τα κείμενα ενός πίνακα. */
    public function restoreAll(mixed $v): mixed
    {
        if (is_array($v)) {
            return array_map(fn($x) => $this->restoreAll($x), $v);
        }
        return is_string($v) ? $this->restore($v) : $v;
    }
}
