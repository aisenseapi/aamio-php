<?php

declare(strict_types=1);

namespace Aamio\Files;

/** A text that is not JSON as Python's json reads it, or bytes that are not the encoding they say: ValueError there. */
final class JsonError extends \InvalidArgumentException
{
}
