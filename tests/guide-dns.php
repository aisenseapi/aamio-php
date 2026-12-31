<?php

declare(strict_types=1);

namespace Aamio;

/**
 * PHP's own dns_get_record as DnsTxt sees it once this file is there, for tests/guide.php: a call from this namespace finds
 * this one first. It gives what the test has put in $GLOBALS['guideDns'] for a name, as PHP gives it, and warns and gives
 * false for a name that is not there.
 */
function dns_get_record(string $name, int $type): array|false
{
    $GLOBALS['guideDnsAsked'][] = $name;
    if (!isset($GLOBALS['guideDns'][$name])) {
        trigger_error('dns_get_record(): DNS Query failed', E_USER_WARNING);

        return false;
    }

    return $GLOBALS['guideDns'][$name];
}
