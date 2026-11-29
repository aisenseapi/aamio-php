<?php

declare(strict_types=1);

namespace Aamio\Qrcast;

/**
 * Two codes side by side, each in its own quiet zone, so a reader reads them as
 * two: a signed card on the left and its proof on the right. The smaller one is
 * centred on the height of the larger. It draws as a code does: Symbol's png,
 * svg and text take it. The same as aamio-python's aamio_qrcast.symbol.Pair.
 */
final class Pair
{
    /** @var array{0: Symbol, 1: Symbol} */
    public readonly array $codes;
    public readonly int $size;

    public function __construct(Symbol $left, Symbol $right)
    {
        $this->codes = [$left, $right];
        $this->size = max($left->size, $right->size);
    }

    /** @return list<list<bool>> each code's own rows with its border, side by side, light above and below the smaller one */
    public function rows(int $border = Symbol::QUIET): array
    {
        $parts = array_map(static fn (Symbol $code): array => $code->rows($border), $this->codes);
        $height = max(array_map('count', $parts));
        $out = array_fill(0, $height, []);
        foreach ($parts as $part) {
            $above = intdiv($height - count($part), 2);
            $light = array_fill(0, count($part[0]), false);
            for ($y = 0; $y < $height; $y++) {
                $out[$y] = array_merge($out[$y], $y - $above >= 0 && $y - $above < count($part) ? $part[$y - $above] : $light);
            }
        }

        return $out;
    }
}
