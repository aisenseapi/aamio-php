<?php

declare(strict_types=1);

namespace Aamio\Files;

/** A transfer that cannot go on, said on the terminal. Exit code 1, unless a kind below says otherwise. */
class TransferError extends \RuntimeException
{
}
