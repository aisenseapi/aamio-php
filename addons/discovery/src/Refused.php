<?php

declare(strict_types=1);

namespace Aamio\Discovery;

/** An argument that cannot be used, refused here before anything was sent or listened to. */
final class Refused extends \RuntimeException
{
    public function __construct(public readonly string $reason, public readonly string $fix)
    {
        parent::__construct($fix);
    }
}
