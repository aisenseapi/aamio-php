<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * The partner gave no ready signal within the wait: no offer was sent and nothing was uploaded, so the same send can be
 * tried again. Exit code 2.
 */
final class NotReady extends Refused
{
}
