<?php

declare(strict_types=1);

namespace Aamio\Discovery;

/** A send that stopped: $sent is how many datagrams the system took before it, 0 when none did. */
final class NotAllSent extends \RuntimeException
{
    public function __construct(string $message, public readonly int $sent)
    {
        parent::__construct($message);
    }
}
