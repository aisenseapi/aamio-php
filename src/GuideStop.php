<?php

declare(strict_types=1);

namespace Aamio;

/** What keeps a guide from being verified: the status that gives it, a code, and what to do. */
final class GuideStop extends \RuntimeException
{
    public function __construct(public readonly string $status, public readonly string $errorCode, string $said, public readonly string $fix)
    {
        parent::__construct($said);
    }
}
