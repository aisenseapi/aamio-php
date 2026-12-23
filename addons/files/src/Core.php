<?php

declare(strict_types=1);

namespace Aamio\Files;

use Aamio\Http;
use Aamio\Runtime;

/**
 * The core this program runs on: aisenseapi/aamio, beside this package as Composer installs it, or with
 * AAMIO_FILES_CORE from a checkout of aamio-php, as a test runs it. The add-on is called through the core's own command,
 * aamio addon files, so it runs as it is enabled in the home.
 */
final class Core
{
    /** The core's command, bin/aamio of the package the runtime's classes come from. */
    public static function bin(): string
    {
        $dir = getenv('AAMIO_FILES_CORE');
        if (is_string($dir) && $dir !== '') {
            return rtrim($dir, '/\\') . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio';
        }

        return dirname((string) (new \ReflectionClass(Runtime::class))->getFileName(), 2) . DIRECTORY_SEPARATOR . 'bin' . DIRECTORY_SEPARATOR . 'aamio';
    }

    /** Where the core's classes were loaded from, for the words a core too old gets. */
    public static function folder(): string
    {
        return dirname((string) (new \ReflectionClass(Runtime::class))->getFileName(), 2);
    }

    /**
     * What is said when the core loaded has no limits() in its transport service, as aisenseapi/aamio 0.4.12 has not:
     * its version and the folder it was loaded from, as the Python edition says it.
     */
    public static function tooOld(): string
    {
        return sprintf('This version needs aisenseapi/aamio 0.4.13 or later in the 0.4 series for files over a local transport. '
            . 'The aamio loaded here is %s, from %s. Install aamio-files again with composer require aisenseapi/aamio-files. Nothing was sent or received.',
            Http::VERSION, self::folder());
    }
}
