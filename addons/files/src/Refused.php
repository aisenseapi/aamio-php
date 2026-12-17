<?php

declare(strict_types=1);

namespace Aamio\Files;

/** Stopped before anything was sent, as the medium, the owner's limit or the add-on's own limits on a file say. Exit code 2. */
final class Refused extends TransferError
{
}
