<?php

declare(strict_types=1);

namespace Aamio;

/**
 * Ed448 signatures, checked and never made: RFC 8032, with nothing but PHP itself.
 *
 * The guide at https://aamio.at/llms.txt is signed with Ed448, and ext-sodium has only Ed25519. What is checked here is
 * public, the key, the text and the signature, so nothing has to take the same time for every input, and there is no
 * signing here because that would.
 *
 * The equation is the one RFC 8032 gives, with the cofactor, 4[S]B = 4R + 4[k]A, which is how OpenSSL checks one, and
 * aamio for Node asks OpenSSL. A key that is a point of small order is refused as well, and so is a first half that is:
 * a key like that fits signatures nobody made with it.
 *
 * A number of the field, modulo p = 2^448 - 2^224 - 1, is 16 limbs of 28 bits, the lowest first, each in an integer of
 * 64 bits. Between two steps a limb can be a little outside its 28 bits, on either side, and whole() gives a number in
 * its one way of being written. A point is three such numbers, x, y and z, and stands for x/z and y/z.
 */
final class Ed448
{
    public const KEY_BYTES = 57;
    public const SIGNATURE_BYTES = 114;

    private const LIMB = 0xfffffff;
    private const ZERO = [0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
    private const ONE = [1, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0, 0];
    /** The curve is x^2 + y^2 = 1 - MINUS_D x^2 y^2. */
    private const MINUS_D = 39081;
    private const P = 'fffffffffffffffffffffffffffffffffffffffffffffffffffffffeffffffffffffffffffffffffffffffffffffffffffffffffffffffff';
    /** The order of the base point, which is 2^446 less REST. */
    private const ORDER = '003fffffffffffffffffffffffffffffffffffffffffffffffffffffff7cca23e9c44edb49aed63690216cc2728dc58f552378c292ab5844f3';
    private const REST = '8335dc163bb124b65129c96fde933d8d723a70aadc873d6d54a7bb0d';
    private const BASE_X = '4f1970c66bed0ded221d15a622bf36da9e146570470f1767ea6de324a3d3a46412ae1af72ab66511433b80e18b00938e2626a82bc70cc05e';
    private const BASE_Y = '693f46716eb6bc248876203756c9c7624bea73736ca3984087789c1e05a0c2d73ad3ff1ce67c39c4fdbd132c4ed7c8ad9808795bf230fa14';

    /** Whether the signature, 114 bytes, is the Ed448 signature of the message by the key, 57 bytes. */
    public static function verify(string $key, string $message, string $signature): bool
    {
        if (strlen($key) !== self::KEY_BYTES || strlen($signature) !== self::SIGNATURE_BYTES) {
            return false;
        }
        $half = substr($signature, 0, self::KEY_BYTES);
        $scalar = bin2hex(strrev(substr($signature, self::KEY_BYTES)));
        $public = self::point($key);
        $first = self::point($half);
        if ($public === null || $first === null || strcmp($scalar, self::ORDER) >= 0 || self::small($public) || self::small($first)) {
            return false;
        }
        // dom4 of RFC 8032: the name, no prehash, and a context of no bytes.
        $challenge = self::reduced(Shake256::hash("SigEd448\0\0" . $half . $key . $message, self::SIGNATURE_BYTES));
        $scalar = self::limbs(substr($scalar, 2));
        // [S]B - [k]A, both at once, bit by bit from the top.
        $base = [self::limbs(self::BASE_X), self::limbs(self::BASE_Y), self::ONE];
        $minus = self::negative($public);
        $points = [1 => $base, 2 => $minus, 3 => self::add($base, $minus)];
        $total = [self::ZERO, self::ONE, self::ONE];
        for ($i = 15; $i >= 0; $i--) {
            for ($bit = 27; $bit >= 0; $bit--) {
                $total = self::double($total);
                $which = (($scalar[$i] >> $bit) & 1) + 2 * (($challenge[$i] >> $bit) & 1);
                if ($which !== 0) {
                    $total = self::add($total, $points[$which]);
                }
            }
        }

        return self::small(self::add($total, self::negative($first)));
    }

    /** The point 57 bytes stand for, or null: a number past the field, a point off the curve and a zero with a sign are none. */
    private static function point(string $data): ?array
    {
        $sign = ord($data[56]) >> 7;
        $y = bin2hex(strrev(substr($data, 0, 56)));
        if ((ord($data[56]) & 0x7f) !== 0 || strcmp($y, self::P) >= 0) {
            return null;
        }
        $y = self::limbs($y);
        // x^2 is u/v, and x is u^3 v (u^5 v^3)^((p-3)/4) when there is such an x at all.
        $square = self::times($y, $y);
        $u = self::plus(self::ONE, $square, -1);
        $v = self::plus(self::ONE, $square, self::MINUS_D);
        $both = self::times($u, $v);
        $start = self::times(self::times($u, $u), $both);
        $x = self::times($start, self::power(self::times($start, self::times($both, $both))));
        if (!self::same(self::times($v, self::times($x, $x)), $u)) {
            return null;
        }
        $written = self::whole($x);
        if ($sign === 1 && $written === self::ZERO) {
            return null;
        }

        return [($written[0] & 1) === $sign ? $x : self::plus(self::ZERO, $x, -1), $y, self::ONE];
    }

    /** x to the power of (p - 3) / 4, which is 2^446 - 2^222 - 1. */
    private static function power(array $x): array
    {
        // Each of these has the power 2^n - 1, whose bits are n ones, and is made from two that have fewer.
        $ones = [1 => $x];
        foreach ([[1, 1], [2, 1], [3, 3], [6, 3], [9, 9], [18, 1], [19, 18], [37, 37], [74, 37], [111, 111], [222, 1]] as [$n, $more]) {
            $ones[$n + $more] = self::times(self::squared($ones[$n], $more), $ones[$more]);
        }

        return self::times(self::squared($ones[223], 223), $ones[222]);
    }

    private static function squared(array $x, int $times): array
    {
        while ($times-- > 0) {
            $x = self::times($x, $x);
        }

        return $x;
    }

    /** Two points added. Complete: no pair of points on the curve is an exception. */
    private static function add(array $one, array $other): array
    {
        [$x1, $y1, $z1] = $one;
        [$x2, $y2, $z2] = $other;
        $a = self::times($z1, $z2);
        $b = self::times($a, $a);
        $c = self::times($x1, $x2);
        $d = self::times($y1, $y2);
        $e = self::times($c, $d);
        $f = self::plus($b, $e, self::MINUS_D);
        $g = self::plus($b, $e, -self::MINUS_D);
        $h = self::times(self::plus($x1, $y1), self::plus($x2, $y2));

        return [
            self::times(self::times($a, $f), self::plus(self::plus($h, $c, -1), $d, -1)),
            self::times(self::times($a, $g), self::plus($d, $c, -1)),
            self::times($f, $g),
        ];
    }

    private static function double(array $point): array
    {
        [$x, $y, $z] = $point;
        $c = self::times($x, $x);
        $d = self::times($y, $y);
        $e = self::plus($c, $d);
        $j = self::plus($e, self::times($z, $z), -2);
        $product = self::times($x, $y);

        return [self::times(self::plus($product, $product), $j), self::times($e, self::plus($c, $d, -1)), self::times($e, $j)];
    }

    private static function negative(array $point): array
    {
        return [self::plus(self::ZERO, $point[0], -1), $point[1], $point[2]];
    }

    /** Whether four times the point is nothing. */
    private static function small(array $point): bool
    {
        [$x, $y, $z] = self::double(self::double($point));

        return self::same($x, self::ZERO) && self::same($y, $z);
    }

    /** The limbs of a number of 448 bits: 28 bits are seven digits of hex. */
    private static function limbs(string $hex): array
    {
        return array_map('hexdec', array_reverse(str_split($hex, 7)));
    }

    /**
     * a * b, a limb of a at a time from the top, all of it moved up by one limb in between.
     *
     * What then goes past 2^448 comes in again as 2^224 + 1. No more than 38 products meet in one limb, so there is room
     * for them in 64 bits as long as a limb of a or b is within 2^28.8 on either side of nothing.
     */
    private static function times(array $a, array $b): array
    {
        [$b0, $b1, $b2, $b3, $b4, $b5, $b6, $b7, $b8, $b9, $b10, $b11, $b12, $b13, $b14, $b15] = $b;
        $r0 = $r1 = $r2 = $r3 = $r4 = $r5 = $r6 = $r7 = $r8 = $r9 = $r10 = $r11 = $r12 = $r13 = $r14 = $r15 = 0;
        for ($i = 15; $i >= 0; $i--) {
            $limb = $a[$i];
            $top = $r15;
            $r15 = $r14 + $limb * $b15;
            $r14 = $r13 + $limb * $b14;
            $r13 = $r12 + $limb * $b13;
            $r12 = $r11 + $limb * $b12;
            $r11 = $r10 + $limb * $b11;
            $r10 = $r9 + $limb * $b10;
            $r9 = $r8 + $limb * $b9;
            $r8 = $r7 + $top + $limb * $b8;
            $r7 = $r6 + $limb * $b7;
            $r6 = $r5 + $limb * $b6;
            $r5 = $r4 + $limb * $b5;
            $r4 = $r3 + $limb * $b4;
            $r3 = $r2 + $limb * $b3;
            $r2 = $r1 + $limb * $b2;
            $r1 = $r0 + $limb * $b1;
            $r0 = $top + $limb * $b0;
        }
        $r = [$r0, $r1, $r2, $r3, $r4, $r5, $r6, $r7, $r8, $r9, $r10, $r11, $r12, $r13, $r14, $r15];
        $past = self::carry($r);
        // As much as 34 bits can be past the top here, so the two limbs that take it hand on what is too much for them.
        foreach ([0, 8] as $i) {
            $r[$i] += $past;
            $r[$i + 1] += $r[$i] >> 28;
            $r[$i] &= self::LIMB;
        }

        return $r;
    }

    /** a + n * b, for an n as small as those above. */
    private static function plus(array $a, array $b, int $n = 1): array
    {
        for ($i = 0; $i < 16; $i++) {
            $a[$i] += $n * $b[$i];
        }
        $past = self::carry($a);
        $a[0] += $past;
        $a[8] += $past;

        return $a;
    }

    /** Brings each limb to its 28 bits, and gives what that leaves past the top. */
    private static function carry(array &$a): int
    {
        $carry = 0;
        for ($i = 0; $i < 16; $i++) {
            $carry += $a[$i];
            $a[$i] = $carry & self::LIMB;
            $carry >>= 28;
        }

        return $carry;
    }

    /** The number in the one way it has of being written, from 0 to p - 1. */
    private static function whole(array $a): array
    {
        while (($past = self::carry($a)) !== 0) {
            $a[0] += $past;
            $a[8] += $past;
        }
        // Only a number of p or more goes past 2^448 with 2^224 + 1 added, and what is left of it there is that less p.
        $less = $a;
        $less[0]++;
        $less[8]++;

        return self::carry($less) === 0 ? $a : $less;
    }

    private static function same(array $a, array $b): bool
    {
        return self::whole($a) === self::whole($b);
    }

    /** 114 bytes, the lowest first, less so many times the order that what is left has 447 bits. */
    private static function reduced(string $digest): array
    {
        $rest = self::limbs(self::REST);
        $n = self::ZERO;
        for ($at = strlen($digest) - 1; $at >= 0; $at--) {
            // 256 n and the next byte. For each 2^446 in that, REST comes in its place.
            $past = $n[15] >> 18;
            $n[15] &= 0x3ffff;
            $carry = ord($digest[$at]);
            for ($i = 0; $i < 16; $i++) {
                $carry += ($n[$i] << 8) + $past * ($rest[$i] ?? 0);
                $n[$i] = $carry & self::LIMB;
                $carry >>= 28;
            }
        }

        return $n;
    }
}
