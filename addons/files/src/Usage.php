<?php

declare(strict_types=1);

namespace Aamio\Files;

/** A wrong command line: said as Python's argparse says it, with exit code 2. */
final class Usage extends \Exception
{
    public function __construct(string $message, public readonly string $usage = Transfer::USAGE, public readonly string $prog = 'aamio-files')
    {
        parent::__construct($message);
    }
}
