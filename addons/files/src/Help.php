<?php

declare(strict_types=1);

namespace Aamio\Files;

/** A help text asked for: printed, and exit code 0. */
final class Help extends \Exception
{
    public function __construct(public readonly string $text)
    {
        parent::__construct('help');
    }
}
