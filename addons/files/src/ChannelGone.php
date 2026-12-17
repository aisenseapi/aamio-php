<?php

declare(strict_types=1);

namespace Aamio\Files;

/** The channel read here has ended at the service: expired, swept, or replaced by another thread. Exit code 3. */
final class ChannelGone extends TransferError
{
}
