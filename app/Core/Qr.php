<?php
declare(strict_types=1);

namespace App\Core;

/**
 * Κωδικοποιητής QR (byte mode, διόρθωση σφαλμάτων M, εκδόσεις 1–10, έως 213 bytes) χωρίς εξαρτήσεις, σε SVG.
 * Ακολουθεί το ISO/IEC 18004: Reed–Solomon στο GF(256) / 0x11D, διαπλοκή μπλοκ, μάσκα με τη μικρότερη ποινή.
 */
final class Qr
{
    /** Κωδικολέξεις συνόλου, ECC ανά μπλοκ, πλήθος μπλοκ — επίπεδο M, εκδόσεις 1–10. */
    private const RAW = [1 => 26, 44, 70, 100, 134, 172, 196, 242, 292, 346];
    private const ECC = [1 => 10, 16, 26, 18, 24, 16, 18, 22, 22, 26];
    private const BLOCKS = [1 => 1, 1, 1, 2, 2, 4, 4, 4, 5, 5];
    private const ALIGN = [1 => [], [6, 18], [6, 22], [6, 26], [6, 30], [6, 34], [6, 22, 38], [6, 24, 42], [6, 26, 46], [6, 28, 50]];

    /** @var list<list<bool>> */
    private array $m = [];
    /** @var list<list<bool>> */
    private array $fn = [];
    private int $size = 0;

    /** SVG του QR για ένα κείμενο (π.χ. διεύθυνση). $px = μέγεθος σε mm (για εκτύπωση). */
    public static function svg(string $text, float $mm = 22): string
    {
        $q = new self();
        $m = $q->encode($text);
        $n = count($m);
        $d = '';
        foreach ($m as $y => $row) {
            foreach ($row as $x => $on) {
                if ($on) {
                    $d .= 'M' . ($x + 4) . ' ' . ($y + 4) . 'h1v1h-1z';
                }
            }
        }
        $v = $n + 8;
        return '<svg xmlns="http://www.w3.org/2000/svg" viewBox="0 0 ' . $v . ' ' . $v . '" width="' . $mm . 'mm" height="' . $mm . 'mm" shape-rendering="crispEdges" role="img" aria-label="QR">'
            . '<rect width="100%" height="100%" fill="#fff"/><path d="' . $d . '" fill="#000"/></svg>';
    }

    /** @return list<list<bool>> πίνακας modules [y][x] */
    public function encode(string $text): array
    {
        $bytes = array_values(unpack('C*', $text) ?: []);
        $len = count($bytes);
        $ver = 0;
        for ($v = 1; $v <= 10; $v++) {
            $cap = (self::RAW[$v] - self::ECC[$v] * self::BLOCKS[$v]) * 8;
            if (4 + ($v < 10 ? 8 : 16) + 8 * $len <= $cap) {
                $ver = $v;
                break;
            }
        }
        if ($ver === 0) {
            throw new \InvalidArgumentException('Το κείμενο είναι μεγάλο για QR έως έκδοση 10.');
        }
        $cap = (self::RAW[$ver] - self::ECC[$ver] * self::BLOCKS[$ver]) * 8;
        // Bits δεδομένων: mode 0100, μήκος, bytes, τερματισμός, συμπλήρωση
        $bits = [];
        $push = static function (int $val, int $n) use (&$bits): void {
            for ($i = $n - 1; $i >= 0; $i--) {
                $bits[] = ($val >> $i) & 1;
            }
        };
        $push(4, 4);
        $push($len, $ver < 10 ? 8 : 16);
        foreach ($bytes as $b) {
            $push($b, 8);
        }
        $push(0, min(4, $cap - count($bits)));
        $push(0, (8 - count($bits) % 8) % 8);
        for ($pad = 0xEC; count($bits) < $cap; $pad ^= 0xEC ^ 0x11) {
            $push($pad, 8);
        }
        $data = [];
        foreach (array_chunk($bits, 8) as $ch) {
            $data[] = bindec(implode('', $ch));
        }
        $cw = self::interleave($data, $ver);

        $this->size = $ver * 4 + 17;
        $this->m = array_fill(0, $this->size, array_fill(0, $this->size, false));
        $this->fn = $this->m;
        $this->functionPatterns($ver);
        $this->codewords($cw);
        // Μάσκα με τη μικρότερη ποινή
        $best = 0;
        $min = PHP_INT_MAX;
        for ($k = 0; $k < 8; $k++) {
            $this->mask($k);
            $this->format($k);
            $p = $this->penalty();
            if ($p < $min) {
                $min = $p;
                $best = $k;
            }
            $this->mask($k);
        }
        $this->mask($best);
        $this->format($best);
        return $this->m;
    }

    /** Δεδομένα → μπλοκ με Reed–Solomon → διαπλοκή. @return list<int> */
    public static function interleave(array $data, int $ver): array
    {
        $nb = self::BLOCKS[$ver];
        $ecl = self::ECC[$ver];
        $raw = self::RAW[$ver];
        $short = $nb - $raw % $nb;
        $shortLen = intdiv($raw, $nb);
        $div = self::divisor($ecl);
        $blocks = [];
        for ($i = 0, $k = 0; $i < $nb; $i++) {
            $dl = $shortLen - $ecl + ($i < $short ? 0 : 1);
            $dat = array_slice($data, $k, $dl);
            $k += $dl;
            $ecc = self::remainder($dat, $div);
            if ($i < $short) {
                $dat[] = -1;   // θέση που λείπει στα κοντά μπλοκ
            }
            $blocks[] = array_merge($dat, $ecc);
        }
        $out = [];
        for ($i = 0, $n = count($blocks[0]); $i < $n; $i++) {
            foreach ($blocks as $b) {
                if ($b[$i] !== -1) {
                    $out[] = $b[$i];
                }
            }
        }
        return $out;
    }

    public static function mul(int $x, int $y): int
    {
        $z = 0;
        for ($i = 7; $i >= 0; $i--) {
            $z = (($z << 1) ^ (($z >> 7) * 0x11D)) & 0xFF;
            $z ^= (($y >> $i) & 1) * $x;
        }
        return $z;
    }

    /** @return list<int> */
    public static function divisor(int $degree): array
    {
        $r = array_fill(0, $degree, 0);
        $r[$degree - 1] = 1;
        $root = 1;
        for ($i = 0; $i < $degree; $i++) {
            for ($j = 0; $j < $degree; $j++) {
                $r[$j] = self::mul($r[$j], $root);
                if ($j + 1 < $degree) {
                    $r[$j] ^= $r[$j + 1];
                }
            }
            $root = self::mul($root, 0x02);
        }
        return $r;
    }

    /** @return list<int> κωδικολέξεις διόρθωσης */
    public static function remainder(array $data, array $div): array
    {
        $r = array_fill(0, count($div), 0);
        foreach ($data as $b) {
            $f = $b ^ array_shift($r);
            $r[] = 0;
            foreach ($div as $i => $c) {
                $r[$i] ^= self::mul($c, $f);
            }
        }
        return $r;
    }

    /** 15 bits πληροφορίας μορφής για επίπεδο M (00) και μάσκα. */
    public static function formatBits(int $mask): int
    {
        $data = (0 << 3) | $mask;
        $rem = $data;
        for ($i = 0; $i < 10; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 9) * 0x537);
        }
        return (($data << 10) | $rem) ^ 0x5412;
    }

    public static function versionBits(int $ver): int
    {
        $rem = $ver;
        for ($i = 0; $i < 12; $i++) {
            $rem = ($rem << 1) ^ (($rem >> 11) * 0x1F25);
        }
        return ($ver << 12) | $rem;
    }

    private function set(int $x, int $y, bool $on): void
    {
        $this->m[$y][$x] = $on;
        $this->fn[$y][$x] = true;
    }

    private function functionPatterns(int $ver): void
    {
        $s = $this->size;
        for ($i = 0; $i < $s; $i++) {
            $this->set(6, $i, $i % 2 === 0);
            $this->set($i, 6, $i % 2 === 0);
        }
        foreach ([[3, 3], [$s - 4, 3], [3, $s - 4]] as [$cx, $cy]) {
            for ($dy = -4; $dy <= 4; $dy++) {
                for ($dx = -4; $dx <= 4; $dx++) {
                    $x = $cx + $dx;
                    $y = $cy + $dy;
                    if ($x >= 0 && $x < $s && $y >= 0 && $y < $s) {
                        $d = max(abs($dx), abs($dy));
                        $this->set($x, $y, $d !== 2 && $d !== 4);
                    }
                }
            }
        }
        $al = self::ALIGN[$ver];
        $na = count($al);
        for ($i = 0; $i < $na; $i++) {
            for ($j = 0; $j < $na; $j++) {
                if (($i === 0 && $j === 0) || ($i === 0 && $j === $na - 1) || ($i === $na - 1 && $j === 0)) {
                    continue;
                }
                for ($dy = -2; $dy <= 2; $dy++) {
                    for ($dx = -2; $dx <= 2; $dx++) {
                        $this->set($al[$i] + $dx, $al[$j] + $dy, max(abs($dx), abs($dy)) !== 1);
                    }
                }
            }
        }
        $this->format(0);   // κρατά τις θέσεις· γράφεται ξανά με την τελική μάσκα
        if ($ver >= 7) {
            $b = self::versionBits($ver);
            for ($i = 0; $i < 18; $i++) {
                $bit = (($b >> $i) & 1) === 1;
                $a = $s - 11 + $i % 3;
                $c = intdiv($i, 3);
                $this->set($a, $c, $bit);
                $this->set($c, $a, $bit);
            }
        }
    }

    private function format(int $mask): void
    {
        $b = self::formatBits($mask);
        $s = $this->size;
        $g = static fn(int $i) => (($b >> $i) & 1) === 1;
        for ($i = 0; $i <= 5; $i++) {
            $this->set(8, $i, $g($i));
        }
        $this->set(8, 7, $g(6));
        $this->set(8, 8, $g(7));
        $this->set(7, 8, $g(8));
        for ($i = 9; $i < 15; $i++) {
            $this->set(14 - $i, 8, $g($i));
        }
        for ($i = 0; $i < 8; $i++) {
            $this->set($s - 1 - $i, 8, $g($i));
        }
        for ($i = 8; $i < 15; $i++) {
            $this->set(8, $s - 15 + $i, $g($i));
        }
        $this->set(8, $s - 8, true);
    }

    private function codewords(array $cw): void
    {
        $s = $this->size;
        $i = 0;
        $n = count($cw) * 8;
        for ($right = $s - 1; $right >= 1; $right -= 2) {
            if ($right === 6) {
                $right = 5;
            }
            for ($vert = 0; $vert < $s; $vert++) {
                for ($j = 0; $j < 2; $j++) {
                    $x = $right - $j;
                    $up = (($right + 1) & 2) === 0;
                    $y = $up ? $s - 1 - $vert : $vert;
                    if (!$this->fn[$y][$x] && $i < $n) {
                        $this->m[$y][$x] = (($cw[$i >> 3] >> (7 - ($i & 7))) & 1) === 1;
                        $i++;
                    }
                }
            }
        }
    }

    private function mask(int $k): void
    {
        for ($y = 0; $y < $this->size; $y++) {
            for ($x = 0; $x < $this->size; $x++) {
                if ($this->fn[$y][$x]) {
                    continue;
                }
                $inv = match ($k) {
                    0 => ($x + $y) % 2 === 0,
                    1 => $y % 2 === 0,
                    2 => $x % 3 === 0,
                    3 => ($x + $y) % 3 === 0,
                    4 => (intdiv($x, 3) + intdiv($y, 2)) % 2 === 0,
                    5 => $x * $y % 2 + $x * $y % 3 === 0,
                    6 => ($x * $y % 2 + $x * $y % 3) % 2 === 0,
                    default => (($x + $y) % 2 + $x * $y % 3) % 2 === 0,
                };
                if ($inv) {
                    $this->m[$y][$x] = !$this->m[$y][$x];
                }
            }
        }
    }

    /** Ποινή κατά το πρότυπο (κανόνες 1, 2, 3, 4). */
    private function penalty(): int
    {
        $s = $this->size;
        $p = 0;
        $dark = 0;
        $finder = static function (array $line) use (&$p): void {
            $str = implode('', array_map(static fn($b) => $b ? '1' : '0', $line));
            $p += 40 * (substr_count($str, '10111010000') + substr_count($str, '00001011101'));
        };
        for ($y = 0; $y < $s; $y++) {
            $row = $this->m[$y];
            $col = array_column($this->m, $y);
            foreach ([$row, $col] as $line) {
                $run = 1;
                for ($x = 1; $x < $s; $x++) {
                    if ($line[$x] === $line[$x - 1]) {
                        $run++;
                    } else {
                        if ($run >= 5) {
                            $p += $run - 2;
                        }
                        $run = 1;
                    }
                }
                if ($run >= 5) {
                    $p += $run - 2;
                }
                $finder($line);
            }
            for ($x = 0; $x < $s; $x++) {
                $dark += $row[$x] ? 1 : 0;
                if ($y + 1 < $s && $x + 1 < $s && $row[$x] === $row[$x + 1] && $row[$x] === $this->m[$y + 1][$x] && $row[$x] === $this->m[$y + 1][$x + 1]) {
                    $p += 3;
                }
            }
        }
        $total = $s * $s;
        $p += intdiv(abs($dark * 20 - $total * 10) + $total - 1, $total) * 10 - 10;
        return $p;
    }
}
