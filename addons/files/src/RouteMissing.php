<?php

declare(strict_types=1);

namespace Aamio\Files;

/**
 * The core found no route to the partner: not online, not in the address book, or bound to no transport. LookupError
 * in the Python edition, said on the offer as no confirmed route, and on any later frame in the core's own words.
 */
final class RouteMissing extends TransferError
{
    /** The core's codes for a partner no route reaches. */
    public const CODES = ['partner_offline', 'unknown_partner', 'transport_unbound'];

    /** $error as a missing route, when its code says it is one; null otherwise. */
    public static function from(\Throwable $error): ?self
    {
        if ($error instanceof \Aamio\Coded && in_array($error->errorCode(), self::CODES, true)) {
            return new self($error->getMessage(), 0, $error);
        }

        return null;
    }
}
