<?php

declare(strict_types=1);

namespace Aamio;

/**
 * SHAKE256 of FIPS 202, in PHP itself: the hash extension has SHA-3 and not this one.
 *
 * Ed448 needs it, and so does the guide at https://aamio.at/llms.txt, whose text is signed by its SHAKE256. The state is
 * 25 numbers of 64 bits, so PHP has to have integers of that size.
 */
final class Shake256
{
    /** The bytes of the input that go in between two rounds of mixing. */
    private const RATE = 136;

    /** What goes into the first number in each of the 24 rounds. */
    private const ROUNDS = [
        0x1, 0x8082, PHP_INT_MIN | 0x808a, PHP_INT_MIN | 0x80008000, 0x808b, 0x80000001, PHP_INT_MIN | 0x80008081, PHP_INT_MIN | 0x8009,
        0x8a, 0x88, 0x80008009, 0x8000000a, 0x8000808b, PHP_INT_MIN | 0x8b, PHP_INT_MIN | 0x8089, PHP_INT_MIN | 0x8003,
        PHP_INT_MIN | 0x8002, PHP_INT_MIN | 0x80, 0x800a, PHP_INT_MIN | 0x8000000a, PHP_INT_MIN | 0x80008081, PHP_INT_MIN | 0x8080, 0x80000001, PHP_INT_MIN | 0x80008008,
    ];

    /** Where the number at 1 goes, and the one it takes the place of after it, each with how far it is turned to the left. */
    private const MOVES = [
        10 => 1, 7 => 3, 11 => 6, 17 => 10, 18 => 15, 3 => 21, 5 => 28, 16 => 36, 8 => 45, 21 => 55, 24 => 2, 4 => 14,
        15 => 27, 23 => 41, 19 => 56, 13 => 8, 12 => 25, 2 => 43, 20 => 62, 14 => 18, 22 => 39, 9 => 61, 6 => 20, 1 => 44,
    ];

    /** The first bytes of SHAKE256 of the data, as many as asked for. */
    public static function hash(string $data, int $bytes): string
    {
        // The end of the input is marked by 1111 1 of SHAKE and the last bit of the block.
        $short = self::RATE - strlen($data) % self::RATE;
        $data .= $short === 1 ? "\x9f" : "\x1f" . str_repeat("\0", $short - 2) . "\x80";
        $state = array_fill(0, 25, 0);
        for ($at = 0, $end = strlen($data); $at < $end; $at += self::RATE) {
            foreach (unpack('P17', $data, $at) as $i => $number) {
                $state[$i - 1] ^= $number;
            }
            $state = self::mixed($state);
        }
        $out = '';
        while (true) {
            $out .= pack('P17', ...array_slice($state, 0, 17));
            if (strlen($out) >= $bytes) {
                return substr($out, 0, $bytes);
            }
            $state = self::mixed($state);
        }
    }

    /** Keccak-f[1600]: the 24 rounds over the whole state. */
    private static function mixed(array $s): array
    {
        $sums = [];
        foreach (self::ROUNDS as $round) {
            for ($x = 0; $x < 5; $x++) {
                $sums[$x] = $s[$x] ^ $s[$x + 5] ^ $s[$x + 10] ^ $s[$x + 15] ^ $s[$x + 20];
            }
            for ($x = 0; $x < 5; $x++) {
                $next = $sums[($x + 1) % 5];
                $change = $sums[($x + 4) % 5] ^ (($next << 1) | (($next >> 63) & 1));
                for ($y = $x; $y < 25; $y += 5) {
                    $s[$y] ^= $change;
                }
            }
            $moving = $s[1];
            foreach (self::MOVES as $to => $turn) {
                $kept = $s[$to];
                // PHP fills in with the sign from the left, so those bits are taken away.
                $s[$to] = ($moving << $turn) | (($moving >> (64 - $turn)) & ~(-1 << $turn));
                $moving = $kept;
            }
            for ($y = 0; $y < 25; $y += 5) {
                [$a, $b, $c, $d, $e] = [$s[$y], $s[$y + 1], $s[$y + 2], $s[$y + 3], $s[$y + 4]];
                $s[$y] = $a ^ (~$b & $c);
                $s[$y + 1] = $b ^ (~$c & $d);
                $s[$y + 2] = $c ^ (~$d & $e);
                $s[$y + 3] = $d ^ (~$e & $a);
                $s[$y + 4] = $e ^ (~$a & $b);
            }
            $s[0] ^= $round;
        }

        return $s;
    }
}
