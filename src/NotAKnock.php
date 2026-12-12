<?php

declare(strict_types=1);

namespace Aamio;

/** A datagram that is not a knock this version takes, with the reason a program reads. */
final class NotAKnock extends \RuntimeException
{
    public function __construct(public readonly string $reason)
    {
        parent::__construct($reason);
    }
}
