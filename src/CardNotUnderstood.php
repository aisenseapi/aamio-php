<?php

declare(strict_types=1);

namespace Aamio;

/** A text that is not a card this version reads. */
final class CardNotUnderstood extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
