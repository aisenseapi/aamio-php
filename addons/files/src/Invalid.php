<?php

declare(strict_types=1);

namespace Aamio\Files;

/** A file, an offer or a packet the add-on does not take, with the reason an agent reads and the fix it is told. */
final class Invalid extends \RuntimeException
{
    public function __construct(public readonly string $reason, string $fix)
    {
        parent::__construct($fix);
    }
}
