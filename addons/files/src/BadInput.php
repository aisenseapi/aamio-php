<?php

declare(strict_types=1);

namespace Aamio\Files;

/** What Python raises for a bad argument, TypeError or KeyError, both answered invalid_input. */
final class BadInput extends \InvalidArgumentException
{
}
