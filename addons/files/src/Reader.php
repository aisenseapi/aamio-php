<?php

declare(strict_types=1);

namespace Aamio\Files;

use Aamio\Channel;

/** One channel the link reads, with a cursor of its own. */
final class Reader
{
    /** The newest message there when the receiver started: an offer at or below it came before, and is passed over. */
    public ?int $floor = null;

    public function __construct(public Channel $channel, public int $after, public ?string $instance)
    {
    }
}
